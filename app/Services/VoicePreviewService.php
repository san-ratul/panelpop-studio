<?php

namespace App\Services;

use App\AI\Exceptions\ProviderException;
use App\AI\ProviderCallContext;
use App\AI\ProviderGateway;
use App\AI\ProviderManager;
use App\AI\Results\AudioResult;
use App\AI\Support\VoiceCatalog;
use App\Enums\ProviderCapability;
use App\Enums\ProviderOperation;
use App\Models\Project;
use App\Models\VoiceProfile;
use App\Services\Voices\VoiceProfileResolver;

/**
 * Character voice preview: synthesizes a short fixed sample line with the
 * selected voice + style so the user can listen before saving.
 *
 * Cost discipline:
 * - The sample text is a single fixed short line, so identical (voice, style)
 *   selections reuse the content-addressed TTS artifact when it already
 *   exists (cachedArtifactPath) — zero extra API cost.
 * - A new selection goes through the standard gateway pipeline (budget
 *   ceiling, ledger, retry), recorded as the `voice_preview` operation.
 * - The preview is NEVER persisted as a production audio asset; it lives
 *   only in the provider's content-addressed artifact cache.
 */
final class VoicePreviewService
{
    /** Short fixed sample line — identical selections stay cache-addressed. */
    public const SAMPLE_TEXT = 'Hi there! This is how I will sound in your cartoon. Let us go on an adventure!';

    public function __construct(
        private readonly ProviderManager $manager,
        private readonly ProviderGateway $gateway,
    ) {}

    /**
     * @return array{mime: string, path: string, disk: string, reused: bool}
     *
     * @throws ProviderException on provider failure
     */
    public function preview(Project $project, ?string $voice, ?string $stylePreset, ?float $speed = null): array
    {
        $instructions = $this->instructionsFor($stylePreset);

        $voiceConfig = [];

        if (is_string($voice) && trim($voice) !== '') {
            $voiceConfig['voice'] = trim($voice);
        }

        if ($speed !== null && is_finite($speed) && $speed > 0) {
            $voiceConfig['speed'] = $speed;
        }

        // Local preset / profile reference or explicit source choice:
        // resolve the provider the SAME way generation does so the preview
        // always matches what the dialogue will sound like.
        $voiceConfig = $this->expandVoiceReference($voiceConfig, $project);

        $providerSlug = is_string($voiceConfig['provider'] ?? null) ? $voiceConfig['provider'] : null;

        $resolved = $providerSlug !== null
            ? $this->manager->resolveExplicit($providerSlug, ProviderCapability::Tts, $project)
            : $this->manager->resolve(ProviderCapability::Tts, $project);

        if ($instructions !== null && $instructions !== '') {
            $voiceConfig['instructions'] = $instructions;
        }

        // Reuse an identical cached artifact when possible (no provider call).
        $cached = $resolved->ttsAdapter()->cachedArtifactPath(self::SAMPLE_TEXT, $voiceConfig);

        if (is_string($cached) && $cached !== '') {
            return [
                'mime' => $this->mimeForExtension(pathinfo($cached, PATHINFO_EXTENSION)),
                'path' => $cached,
                'disk' => (string) config('ai.artifact_disk'),
                'reused' => true,
            ];
        }

        /** @var AudioResult $result */
        $result = $this->gateway->call(
            $resolved,
            ['kind' => 'voice_preview', 'text_chars' => (string) mb_strlen(self::SAMPLE_TEXT)],
            fn (): AudioResult => $resolved->ttsAdapter()->synthesize(self::SAMPLE_TEXT, $voiceConfig),
            new ProviderCallContext($project->id, null, $project->user_id, ProviderOperation::VoicePreview),
        );

        return [
            'mime' => $result->mime,
            'path' => $result->path,
            'disk' => $result->disk,
            'reused' => false,
        ];
    }

    /**
     * Resolves the instruction string for a style preset value. Unknown or
     * "natural" presets produce no instructions.
     */
    /**
     * Expands preset/profile voice references and the explicit source
     * choice into the config the TTS adapter consumes — mirrors the
     * generation job's withVoiceProfile() so previews are honest.
     */
    private function expandVoiceReference(array $voiceConfig, Project $project): array
    {
        $voice = $voiceConfig['voice'] ?? null;

        if (is_string($voice) && preg_match('/^profile:(\d+)$/', $voice, $matches) === 1) {
            $profile = VoiceProfile::query()
                ->where('user_id', $project->user_id)
                ->find((int) $matches[1]);

            if ($profile !== null) {
                unset($voiceConfig['voice']);
                $voiceConfig = array_merge($voiceConfig, app(VoiceProfileResolver::class)->resolveForConfig($profile, 'voxcpm2'));
                // The expanded reference conditions the LOCAL model — the
                // preview must synthesize with the same provider.
                $voiceConfig['provider'] = $profile->provider === 'voxcpm2' ? 'voxcpm2' : ($voiceConfig['provider'] ?? null);
            }
        } elseif (is_string($voice) && str_starts_with($voice, 'preset:')) {
            $preset = app(VoiceProfileResolver::class)->resolvePresetForConfig($voice);

            if ($preset !== null) {
                unset($voiceConfig['voice']);
                $voiceConfig = array_merge($voiceConfig, $preset);
                $voiceConfig['provider'] = 'voxcpm2';
            }
        }

        return $voiceConfig;
    }

    private function instructionsFor(?string $stylePreset): ?string
    {
        if (! is_string($stylePreset) || $stylePreset === '' || $stylePreset === 'natural' || $stylePreset === 'custom') {
            return null;
        }

        foreach (VoiceCatalog::stylePresets() as $preset) {
            if ($preset['value'] === $stylePreset) {
                return $preset['instructions'] !== '' ? $preset['instructions'] : null;
            }
        }

        return null;
    }

    private function mimeForExtension(string $extension): string
    {
        return match (strtolower($extension)) {
            'mp3' => 'audio/mpeg',
            'opus' => 'audio/opus',
            'aac' => 'audio/aac',
            'flac' => 'audio/flac',
            'pcm' => 'audio/pcm',
            default => 'audio/wav',
        };
    }
}
