<?php

namespace App\Services\Voices;

use App\Models\User;
use App\Models\VoiceProfile;
use Illuminate\Support\Facades\Storage;

/**
 * Maps a reusable VoiceProfile into the per-provider voiceConfig the TTS
 * adapters understand, resolved against the provider that will actually
 * synthesize (a profile created for another provider degrades to the
 * provider's default voice — never a silent mismatch).
 *
 * Capability semantics (exposed honestly in the UI):
 * - voxcpm2: zero-shot CLONING via reference audio + transcript
 *   (reference_disk/reference_path/reference_text in the config).
 * - elevenlabs: a saved/created provider voice id (config['voice']).
 * - openai / replicate: built-in voice names only — profiles are not
 *   supported by those adapters and resolve to the provider default.
 */
final class VoiceProfileResolver
{
    /**
     * LOCAL PRESET VOICES: resolves a "preset:{slug}" voice reference into
     * the VoxCPM2 reference-audio conditioning config (shared system sample
     * from config/local_ai.php — no database row involved). Legacy slugs
     * from before the 10-preset rework map onto their closest current
     * preset so old character assignments keep synthesizing.
     *
     * @return array<string, mixed>|null null when the voice is not a preset
     */
    public function resolvePresetForConfig(string $voice): ?array
    {
        if (preg_match('/^preset:([a-z0-9\-]+)$/', $voice, $matches) !== 1) {
            return null;
        }

        $slug = $matches[1];

        $aliases = (array) config('local_ai.voxcpm2.legacy_preset_aliases', []);
        if (is_string($aliases[$slug] ?? null) && $aliases[$slug] !== '') {
            $slug = $aliases[$slug];
        }

        $presets = (array) config('local_ai.voxcpm2.presets', []);
        $preset = $presets[$slug] ?? null;

        if ($preset === null) {
            return null;
        }

        $config = [
            'reference_disk' => (string) config('local_ai.voxcpm2.preset_disk', 'media-private'),
            'reference_path' => $preset['sample_path'],
            'reference_text' => $preset['transcript'],
            'voice_preset' => $slug,
        ];

        // Preset generation parameters are part of the voice identity.
        // cfg/timesteps are technical (never set per character — the
        // CharacterVoiceConfig rule rejects unknown keys), so the preset
        // wins. Speed is exposed as a FALLBACK: an explicit character-level
        // speed (voiceConfig.speed) beats the preset default, which the
        // provider resolves via preset_speed.
        if (isset($preset['cfg_value']) && is_numeric($preset['cfg_value'])) {
            $config['cfg'] = (float) $preset['cfg_value'];
        }

        if (isset($preset['inference_timesteps']) && is_numeric($preset['inference_timesteps'])) {
            $config['timesteps'] = (int) $preset['inference_timesteps'];
        }

        if (isset($preset['speed']) && is_numeric($preset['speed'])) {
            $config['preset_speed'] = (float) $preset['speed'];
        }

        return $config;
    }

    /**
     * The built-in preset library for the Voice Studio / voice picker:
     * exactly the configured presets, keyed by slug with presentation
     * metadata. Sample existence is reported (the UI marks presets whose
     * reference samples have not been generated yet).
     *
     * @return list<array<string, mixed>>
     */
    public function presetLibrary(): array
    {
        $disk = (string) config('local_ai.voxcpm2.preset_disk', 'media-private');
        $storage = Storage::disk($disk);

        $library = [];

        foreach ((array) config('local_ai.voxcpm2.presets', []) as $slug => $preset) {
            if (! is_array($preset) || ! is_string($slug) || $slug === '') {
                continue;
            }

            $samplePath = is_string($preset['sample_path'] ?? null) ? $preset['sample_path'] : null;

            $library[] = [
                'value' => 'preset:'.$slug,
                'slug' => $slug,
                'label' => is_string($preset['label'] ?? null) ? $preset['label'] : $slug,
                'description' => is_string($preset['description'] ?? null) ? $preset['description'] : null,
                'category' => is_string($preset['category'] ?? null) ? $preset['category'] : 'other',
                'gender' => is_string($preset['gender'] ?? null) ? $preset['gender'] : null,
                'language' => 'en',
                'speed' => isset($preset['speed']) && is_numeric($preset['speed']) ? (float) $preset['speed'] : 1.0,
                'cfg_value' => isset($preset['cfg_value']) && is_numeric($preset['cfg_value']) ? (float) $preset['cfg_value'] : null,
                'inference_timesteps' => isset($preset['inference_timesteps']) && is_numeric($preset['inference_timesteps']) ? (int) $preset['inference_timesteps'] : null,
                'sample_ready' => $samplePath !== null && $storage->exists($samplePath),
            ];
        }

        return $library;
    }

    /**
     * @return array<string, mixed> additions merged into the voice config
     */
    public function resolveForConfig(VoiceProfile $profile, string $targetProvider): array
    {
        if ($profile->provider === $targetProvider) {
            if ($targetProvider === 'voxcpm2') {
                if (! $profile->isCloned() || $profile->sample === null) {
                    return [];
                }

                return [
                    'reference_disk' => $profile->sample->disk,
                    'reference_path' => $profile->sample->path,
                    'reference_text' => $profile->reference_text,
                    'voice_profile_id' => $profile->id,
                ];
            }

            if ($targetProvider === 'elevenlabs' && is_string($profile->provider_voice_id) && $profile->provider_voice_id !== '') {
                return [
                    'voice' => $profile->provider_voice_id,
                    'voice_profile_id' => $profile->id,
                ];
            }
        }

        // Cross-provider profiles carry no portable voice data: the target
        // provider's default voice is used (the character config keeps the
        // profile id so re-assigning later still works).
        return ['voice_profile_id' => $profile->id];
    }

    /**
     * Resolves a profile owned by the given user (ownership check at the
     * call sites via this method — never accept arbitrary ids).
     */
    public function forUser(User $user, int $profileId): ?VoiceProfile
    {
        return VoiceProfile::query()->where('user_id', $user->id)->find($profileId);
    }
}
