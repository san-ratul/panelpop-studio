<?php

namespace App\Services\Voices;

use App\AI\Exceptions\ProviderConfigurationException;
use App\AI\ProviderManager;
use App\AI\Providers\ElevenLabs\ElevenLabsTtsProvider;
use App\AI\Support\SecretRedactor;
use App\Enums\ProviderCapability;
use App\Models\ElevenLabsVoice;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * ElevenLabs voice-library cache (AITUBER mission §10): syncs the provider
 * voice catalog into the local table and serves the library UI's
 * search/filter queries. The provider API is the only source of voices —
 * nothing is hardcoded. Sync failures surface the provider's actionable
 * message (missing credential, free-tier voice-library restriction, …).
 */
final class ElevenLabsVoiceCatalog
{
    /** Hosts a preview URL may point at (ElevenLabs and its documented CDN). */
    private const PREVIEW_HOST_ALLOWLIST = [
        'api.elevenlabs.io',
        'storage.googleapis.com',
        // Provider-controlled subdomains (cdn.*, api.* residency endpoints).
        'elevenlabs.io',
    ];

    /** Safety cap for the full-sync loop (CLI/tests); web sync is chunked. */
    private const MAX_SHARED_PAGES = 400;

    public function __construct(
        private readonly ProviderManager $providers,
    ) {}

    /**
     * Refresh the cached catalog from the provider's ACCOUNT voices and
     * shared library pages until exhausted. Prefer syncAccountVoices() +
     * syncSharedPage() for request-scoped syncs — this full variant is for
     * CLI/tests. Returns the number of upserted voices.
     */
    public function sync(): int
    {
        $count = $this->syncAccountVoices();

        $page = 1;

        do {
            $result = $this->syncSharedPage($page);
            $count += $result['synced'];
            $page++;
        } while ($result['has_more'] && $page <= self::MAX_SHARED_PAGES);

        return $count;
    }

    /**
     * Sync the account's own voices (premade + cloned, GET /v1/voices).
     * These are the voices the account can ALWAYS use for TTS.
     */
    public function syncAccountVoices(): int
    {
        $voices = $this->adapter()->listVoices();

        return $this->upsertVoices($voices, 'account');
    }

    /**
     * Sync ONE page (≤ 100 voices) of the provider's shared voice library.
     * Upsert-by-voice_id makes repeated syncs and overlapping pages
     * duplicate-free. Returns the page cursor for the caller-driven loop.
     *
     * @return array{synced: int, page: int, has_more: bool, provider_total: ?int}
     */
    public function syncSharedPage(int $page): array
    {
        $result = $this->adapter()->listSharedVoicesPage($page);

        $synced = $this->upsertVoices($result['voices'], 'shared');

        return [
            'synced' => $synced,
            'page' => $page,
            'has_more' => $result['has_more'],
            'provider_total' => $result['total'],
        ];
    }

    /**
     * Upsert provider voice objects into the cache table, keyed by the
     * provider's voice_id (unique) — never duplicates, never wipes.
     *
     * @param  list<array<string, mixed>>  $voices
     */
    private function upsertVoices(array $voices, string $source): int
    {
        $syncedAt = now();

        DB::transaction(function () use ($voices, $source, $syncedAt): void {
            foreach ($voices as $voice) {
                $labels = is_array($voice['labels'] ?? null) ? $voice['labels'] : [];

                // Shared-library voices expose gender/age/accent/use_case as
                // top-level fields; account voices carry them in `labels`.
                $attributes = [
                    'voice_id' => (string) ($voice['voice_id'] ?? ''),
                    'name' => (string) ($voice['name'] ?? 'Unnamed voice'),
                    'category' => $this->stringOrNull($voice['category'] ?? null, 60),
                    'gender' => $this->stringOrNull($voice['gender'] ?? $labels['gender'] ?? null, 40),
                    'age' => $this->stringOrNull($voice['age'] ?? $labels['age'] ?? null, 40),
                    'accent' => $this->stringOrNull($voice['accent'] ?? $labels['accent'] ?? null, 80),
                    'language' => $this->stringOrNull($voice['language'] ?? null, 20),
                    'use_case' => $this->stringOrNull($voice['use_case'] ?? $labels['use_case'] ?? null, 80),
                    'description' => $this->stringOrNull($voice['description'] ?? null, 2000),
                    'preview_url' => $this->safePreviewUrl($voice['preview_url'] ?? null),
                    'free_users_allowed' => ! isset($voice['free_users_allowed']) || (bool) $voice['free_users_allowed'],
                    'labels' => $labels === [] ? null : $labels,
                    'source' => $source,
                    'synced_at' => $syncedAt,
                ];

                if ($attributes['voice_id'] === '') {
                    continue;
                }

                ElevenLabsVoice::query()->updateOrCreate(
                    ['voice_id' => $attributes['voice_id']],
                    $attributes,
                );
            }
        });

        return count($voices);
    }

    /**
     * Search/filter the cached library.
     *
     * @return LengthAwarePaginator<ElevenLabsVoice>
     */
    public function search(?string $query = null, ?string $gender = null, ?string $category = null, ?string $useCase = null, ?string $language = null, int $perPage = 24): LengthAwarePaginator
    {
        $query = trim((string) $query);

        return ElevenLabsVoice::query()
            ->when($query !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$query}%")
                ->orWhere('description', 'like', "%{$query}%")
                ->orWhere('accent', 'like', "%{$query}%")))
            ->when($gender !== null && $gender !== '', fn ($q) => $q->where('gender', $gender))
            ->when($category !== null && $category !== '', fn ($q) => $q->where('category', $category))
            ->when($useCase !== null && $useCase !== '', fn ($q) => $q->where('use_case', $useCase))
            ->when($language !== null && $language !== '', fn ($q) => $q->where('language', $language))
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Distinct filter facet values for the library/picker UIs (ordered,
     * non-null — small lists cached per request).
     *
     * @return array{genders: list<string>, categories: list<string>, use_cases: list<string>, languages: list<string>}
     */
    public function facets(): array
    {
        return [
            'genders' => ElevenLabsVoice::query()->whereNotNull('gender')->distinct()->orderBy('gender')->pluck('gender')->all(),
            'categories' => ElevenLabsVoice::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category')->all(),
            'use_cases' => ElevenLabsVoice::query()->whereNotNull('use_case')->distinct()->orderBy('use_case')->pluck('use_case')->all(),
            'languages' => ElevenLabsVoice::query()->whereNotNull('language')->distinct()->orderBy('language')->pluck('language')->all(),
        ];
    }

    public function lastSyncedAt(): ?CarbonInterface
    {
        $latest = ElevenLabsVoice::query()->orderByDesc('synced_at')->first();

        return $latest?->synced_at;
    }

    /**
     * Whether a preview URL may be proxied: HTTPS only, no credentials or
     * ports, host on the provider allowlist (SSRF protection — the URL comes
     * from the provider API, but the proxy never becomes an open relay).
     */
    public static function isAllowedPreviewUrl(?string $url): bool
    {
        if ($url === null || $url === '') {
            return false;
        }

        $parts = parse_url($url);

        if ($parts === false
            || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port'])) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');

        foreach (self::PREVIEW_HOST_ALLOWLIST as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------

    private function adapter(): ElevenLabsTtsProvider
    {
        $resolved = $this->providers->resolve(ProviderCapability::Tts);

        if ($resolved->provider !== 'elevenlabs') {
            throw new ProviderConfigurationException(sprintf(
                'The configured TTS provider is "%s", not ElevenLabs. Switch the TTS provider in Settings → AI Providers to use the ElevenLabs voice library.',
                $resolved->provider,
            ));
        }

        $adapter = $resolved->ttsAdapter();

        if (! $adapter instanceof ElevenLabsTtsProvider) {
            throw new ProviderConfigurationException('The resolved TTS adapter does not implement the ElevenLabs voice catalog.');
        }

        return $adapter;
    }

    private function stringOrNull(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : SecretRedactor::message(mb_substr($trimmed, 0, $max));
    }

    private function safePreviewUrl(mixed $value): ?string
    {
        if (! is_string($value) || ! self::isAllowedPreviewUrl($value)) {
            return null;
        }

        return $value;
    }
}
