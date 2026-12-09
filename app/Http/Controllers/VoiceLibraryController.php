<?php

namespace App\Http\Controllers;

use App\AI\Exceptions\ProviderConfigurationException;
use App\AI\Exceptions\ProviderException;
use App\AI\Http\ProviderHttpClient;
use App\AI\ProviderManager;
use App\Enums\ProviderCapability;
use App\Models\ElevenLabsVoice;
use App\Services\Voices\ElevenLabsVoiceCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Voice library (AITUBER mission §10): search/filter the synced ElevenLabs
 * catalog, refresh it from the provider API (chunked, request-scoped), and
 * proxy audited previews. The catalog itself lives in the provider — this is
 * a refreshable cache. Sync walks the ACCOUNT voices plus the provider's
 * SHARED voice library one page per request so no single HTTP call exceeds
 * the provider's page limits or a PHP request budget.
 */
class VoiceLibraryController extends Controller
{
    public function __construct(
        private readonly ElevenLabsVoiceCatalog $catalog,
        private readonly ProviderHttpClient $http,
    ) {}

    public function index(Request $request): Response
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'gender' => ['nullable', 'string', 'max:40'],
            'category' => ['nullable', 'string', 'max:60'],
            'use_case' => ['nullable', 'string', 'max:80'],
            'language' => ['nullable', 'string', 'max:20'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $voices = $this->catalog->search(
            $data['q'] ?? null,
            $data['gender'] ?? null,
            $data['category'] ?? null,
            $data['use_case'] ?? null,
            $data['language'] ?? null,
        );

        $facets = $this->catalog->facets();

        return Inertia::render('Voices/Index', [
            'voices' => $voices->through(fn (ElevenLabsVoice $voice) => self::present($voice)),
            'filters' => [
                'q' => $data['q'] ?? '',
                'gender' => $data['gender'] ?? '',
                'category' => $data['category'] ?? '',
                'use_case' => $data['use_case'] ?? '',
                'language' => $data['language'] ?? '',
            ],
            'facetGenders' => $facets['genders'],
            'facetCategories' => $facets['categories'],
            'facetUseCases' => $facets['use_cases'],
            'facetLanguages' => $facets['languages'],
            'totalVoices' => ElevenLabsVoice::query()->count(),
            'lastSyncedAt' => $this->catalog->lastSyncedAt()?->toISOString(),
            'providerConfigured' => $this->isConfigured(),
            'ttsProvider' => $this->ttsProviderName(),
        ]);
    }

    /**
     * JSON search powering the character voice picker (compact card grid):
     * same query as the library page, paginated JSON, facets included so
     * the picker's filter selects fill in one request.
     */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'gender' => ['nullable', 'string', 'max:40'],
            'use_case' => ['nullable', 'string', 'max:80'],
            'language' => ['nullable', 'string', 'max:20'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:8', 'max:60'],
        ]);

        $voices = $this->catalog->search(
            $data['q'] ?? null,
            $data['gender'] ?? null,
            null,
            $data['use_case'] ?? null,
            $data['language'] ?? null,
            $data['per_page'] ?? 24,
        );

        return response()->json([
            'data' => collect($voices->items())->map(fn (ElevenLabsVoice $voice) => self::present($voice))->values(),
            'current_page' => $voices->currentPage(),
            'last_page' => $voices->lastPage(),
            'per_page' => $voices->perPage(),
            'total' => $voices->total(),
            'facets' => $this->catalog->facets(),
            'stored_voices' => ElevenLabsVoice::query()->count(),
        ]);
    }

    /**
     * Sync step 1: the account's own voices + shared-library page 1.
     * Returns JSON so the UI can continue walking pages via syncPage()
     * without ever firing one giant request.
     */
    public function sync(Request $request): JsonResponse
    {
        try {
            $accountSynced = $this->catalog->syncAccountVoices();
            $result = $this->catalog->syncSharedPage(1);
        } catch (ProviderConfigurationException|ProviderException $exception) {
            return $this->syncFailure($exception);
        }

        return response()->json([
            ...$this->syncPayload($result),
            'account_synced' => $accountSynced,
            'message' => sprintf('Synced %d account voices + %d shared-library voices.', $accountSynced, $result['synced']),
        ]);
    }

    /**
     * Sync step 2+: one shared-library page per request (cursor-free numeric
     * pagination — the provider contract verified live 2026-11-02).
     */
    public function syncPage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);

        try {
            $result = $this->catalog->syncSharedPage((int) $data['page']);
        } catch (ProviderConfigurationException|ProviderException $exception) {
            return $this->syncFailure($exception);
        }

        return response()->json($this->syncPayload($result));
    }

    /**
     * Proxy a voice preview from the provider's CDN. The URL originates
     * from the synced catalog (host-allowlisted at sync time) — this proxy
     * never fetches arbitrary user-supplied URLs.
     */
    public function preview(ElevenLabsVoice $voice)
    {
        $url = $voice->preview_url;

        if (! ElevenLabsVoiceCatalog::isAllowedPreviewUrl($url)) {
            abort(404, 'This voice has no cached preview URL.');
        }

        try {
            $response = $this->http->build('elevenlabs', null, 30)->get($url);
        } catch (ConnectionException) {
            abort(504, 'The preview could not be fetched from the provider.');
        }

        if (! $response->successful()) {
            abort(502, 'The provider did not return the preview audio.');
        }

        $contentType = strtolower(trim($response->header('Content-Type')));
        $body = $response->body();

        // Provider CDNs may serve the MP3 previews mislabeled (observed:
        // Content-Type text/plain). Accept audio/* and octet-stream, and
        // otherwise fall back to the MP3 magic bytes (ID3 tag or MPEG frame
        // sync) — the host allowlist above remains the security boundary;
        // this only keeps mislabeled-but-real provider audio working.
        $isMp3ByMagic = str_starts_with($body, 'ID3')
            || (strlen($body) >= 2 && $body[0] === "\xFF" && (ord($body[1]) & 0xE0) === 0xE0);

        $isAudio = str_starts_with($contentType, 'audio/')
            || str_contains($contentType, 'octet-stream')
            || $isMp3ByMagic;

        if ($contentType === '' || ! $isAudio) {
            abort(502, 'The provider response was not audio.');
        }

        return response($body, 200, [
            'Content-Type' => $isMp3ByMagic ? 'audio/mpeg' : $contentType,
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public static function present(ElevenLabsVoice $voice): array
    {
        return [
            'id' => $voice->id,
            'voice_id' => $voice->voice_id,
            'name' => $voice->name,
            'category' => $voice->category,
            'gender' => $voice->gender,
            'age' => $voice->age,
            'accent' => $voice->accent,
            'language' => $voice->language,
            'use_case' => $voice->use_case,
            'description' => $voice->description,
            'has_preview' => ElevenLabsVoiceCatalog::isAllowedPreviewUrl($voice->preview_url),
            'free_users_allowed' => $voice->free_users_allowed,
            'source' => $voice->source,
            'labels' => $voice->labels,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function syncPayload(array $result): array
    {
        return [
            'page' => $result['page'],
            'synced' => $result['synced'],
            'has_more' => $result['has_more'],
            'provider_total' => $result['provider_total'],
            'stored_voices' => ElevenLabsVoice::query()->count(),
            'last_synced_at' => $this->catalog->lastSyncedAt()?->toISOString(),
        ];
    }

    private function syncFailure(ProviderException $exception): JsonResponse
    {
        return response()->json([
            'message' => 'Voice library sync failed: '.$exception->getMessage(),
        ], 422);
    }

    private function isConfigured(): bool
    {
        return $this->ttsProviderName() === 'elevenlabs';
    }

    private function ttsProviderName(): string
    {
        try {
            $resolved = app(ProviderManager::class)->resolve(ProviderCapability::Tts);
        } catch (ProviderConfigurationException) {
            return '';
        }

        return $resolved->provider;
    }
}
