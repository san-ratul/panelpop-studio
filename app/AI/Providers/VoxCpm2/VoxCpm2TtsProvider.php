<?php

namespace App\AI\Providers\VoxCpm2;

use App\AI\Contracts\ConfigurableProvider;
use App\AI\Contracts\TtsProvider;
use App\AI\Exceptions\ProviderConfigurationException;
use App\AI\LocalAi\LocalAiClient;
use App\AI\LocalAi\LocalAiException;
use App\AI\ResolvedProvider;
use App\AI\Results\AudioResult;
use App\AI\Support\AudioMagic;
use App\AI\Support\RequestFingerprint;
use App\Services\Gpu\GpuResourceManager;
use Illuminate\Support\Facades\Storage;

/**
 * Local VoxCPM2 TTS adapter through the helper service
 * (local_ai/voxcpm2_service.py) wrapping the pip-installed voxcpm package
 * (openbmb/VoxCPM2 weights cached at F:\AI\VoxCPM2\huggingface\hub).
 *
 * ACTUAL MODEL CAPABILITIES (verified against the installed voxcpm 2.0.3
 * VoxCPM.generate() API): text synthesis with optional ZERO-SHOT VOICE
 * CLONING via `prompt_wav_path` + `prompt_text` (continuation mode) and/or
 * `reference_wav_path` (structurally isolated reference tokens; combined
 * ref+continuation mode when both are given). There are NO built-in preset
 * voices, NO permanent in-model voice profiles and NO multi-speaker voice
 * library: custom voices are reference-audio conditioning persisted by
 * THIS app (voice_profiles), not by the model. There is NO native speed,
 * seed or emotion control — speaking speed is applied by the helper
 * service as a pitch-preserving time stretch toward (natural anchor ×
 * speed). The native waveform rate is 48 kHz (AudioVAE out_sample_rate);
 * the WAV header is never taken from the request.
 *
 * voiceConfig keys: reference_disk|reference_path (WAV on a Laravel disk),
 * reference_text (transcript), cfg (guidance), timesteps, denoise,
 * speed (0.75–1.5, clamped), normalize_text, seed.
 */
final class VoxCpm2TtsProvider implements ConfigurableProvider, TtsProvider
{
    private ?ResolvedProvider $resolved = null;

    public function __construct(
        private readonly LocalAiClient $local,
        private readonly GpuResourceManager $gpu,
    ) {}

    public function configure(ResolvedProvider $provider): void
    {
        $this->resolved = $provider;
    }

    public function synthesize(string $text, array $voiceConfig = []): AudioResult
    {
        $this->assertConfigured();

        $text = trim($text);

        if ($text === '') {
            throw new ProviderConfigurationException(
                'The text to synthesize is empty. Provide the narration text or dialogue line text.',
            );
        }

        $maxChars = max(1, (int) config('local_ai.voxcpm2.limits.max_text_chars', 10000));

        if (mb_strlen($text) > $maxChars) {
            throw new ProviderConfigurationException(sprintf(
                'The text to synthesize is %d characters, exceeding the configured VoxCPM2 limit of %d characters. Split the text into shorter blocks.',
                mb_strlen($text),
                $maxChars,
            ));
        }

        $reference = $this->referenceAudio($voiceConfig);

        $body = [
            'text' => $text,
            'reference_wav' => $reference['base64'],
            'reference_text' => $reference['text'],
            'cfg_value' => $this->cfgValue($voiceConfig),
            'inference_timesteps' => $this->timesteps($voiceConfig),
            'denoise' => (bool) ($voiceConfig['denoise'] ?? false),
            'speed' => $this->speed($voiceConfig),
            'normalize_text' => (bool) ($voiceConfig['normalize_text'] ?? true),
        ];

        if (($seed = $voiceConfig['seed'] ?? null) !== null && is_numeric($seed)) {
            $body['seed'] = max(0, min(2147483647, (int) $seed));
        }

        return $this->gpu->run('voxcpm2', function () use ($body, $text, $reference): AudioResult {
            $response = $this->local->postJson($this->serviceUrl(), 'generate', $body, $this->timeoutSeconds());

            if ($response->status() === 400) {
                $message = is_string($response->json('error')) ? $response->json('error') : 'The VoxCPM2 service rejected the synthesis request.';
                throw LocalAiException::service(LocalAiException::sanitize($message), 400);
            }

            if (! $response->successful()) {
                throw LocalAiException::service(LocalAiException::sanitize(sprintf(
                    'The VoxCPM2 service returned HTTP %d while synthesizing.',
                    $response->status(),
                )), $response->status());
            }

            $file = $response->json('file');

            if (! is_string($file) || trim($file) === '') {
                throw LocalAiException::service('The VoxCPM2 service did not return a generated audio file.');
            }

            $bytesResponse = $this->local->getFile($this->serviceUrl(), 'file/'.rawurlencode($file), $this->timeoutSeconds());

            if (! $bytesResponse->successful()) {
                throw LocalAiException::service('The generated VoxCPM2 audio could not be downloaded from the service.');
            }

            $bytes = $bytesResponse->body();

            if (! is_string($bytes) || $bytes === '' || ! AudioMagic::isWav($bytes)) {
                throw LocalAiException::service('The VoxCPM2 service returned data that is not a WAV audio stream.');
            }

            $durationMs = AudioMagic::wavDurationMs($bytes);

            $fingerprint = RequestFingerprint::generate('voxcpm2', $this->resolvedModel(), [
                'text' => $text,
                'reference' => $reference['fingerprint'],
                'cfg' => $body['cfg_value'],
                'timesteps' => $body['inference_timesteps'],
                'speed' => $body['speed'],
                'seed' => $body['seed'] ?? null,
            ]);

            $disk = (string) config('ai.artifact_disk');
            $path = sprintf('voxcpm2/audio/%s.wav', $fingerprint);

            Storage::disk($disk)->put($path, $bytes);

            return new AudioResult(
                disk: $disk,
                path: $path,
                mime: 'audio/wav',
                sizeBytes: strlen($bytes),
                durationMs: $durationMs,
                usage: null,
                costActual: 0.0,
                meta: [
                    'provider' => 'voxcpm2',
                    'model' => $this->resolvedModel(),
                    'input_chars' => mb_strlen($text),
                    'sample_rate' => (int) config('local_ai.voxcpm2.sample_rate', 48000),
                    'voice_conditioning' => $reference['fingerprint'] !== null ? 'reference_audio_clone' : 'default_voice',
                    'reference_text' => $reference['text'] !== null ? mb_substr($reference['text'], 0, 500) : null,
                    'cfg_value' => $body['cfg_value'],
                    'inference_timesteps' => $body['inference_timesteps'],
                    'speed' => $body['speed'],
                    'voice_preset' => $voiceConfig['voice_preset'] ?? null,
                    'inference_mode' => 'local_gpu',
                    'generation_ms' => is_numeric($response->json('generation_ms')) ? (int) $response->json('generation_ms') : null,
                    'peak_vram_mb' => is_numeric($response->json('peak_vram_mb')) ? (int) $response->json('peak_vram_mb') : null,
                    'pace_stretch' => $response->json('pace_stretch'),
                    'raw_duration_ms' => is_numeric($response->json('raw_duration_ms')) ? (int) $response->json('raw_duration_ms') : null,
                ],
            );
        }, 'voxcpm2 tts synthesis');
    }

    public function cachedArtifactPath(string $text, array $voiceConfig = []): ?string
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        try {
            $this->assertConfigured();

            $reference = $this->referenceAudio($voiceConfig);

            $seed = $voiceConfig['seed'] ?? null;

            $fingerprint = RequestFingerprint::generate('voxcpm2', $this->resolvedModel(), [
                'text' => $text,
                'reference' => $reference['fingerprint'],
                'cfg' => $this->cfgValue($voiceConfig),
                'timesteps' => $this->timesteps($voiceConfig),
                'speed' => $this->speed($voiceConfig),
                'seed' => is_numeric($seed) ? max(0, min(2147483647, (int) $seed)) : null,
            ]);

            $path = sprintf('voxcpm2/audio/%s.wav', $fingerprint);

            return Storage::disk((string) config('ai.artifact_disk'))->exists($path) ? $path : null;
        } catch (ProviderConfigurationException) {
            return null;
        }
    }

    /**
     * Reads the reference WAV (zero-shot clone sample) from storage when the
     * voice config carries one. Returns base64 bytes for the service body
     * plus a stable fingerprint for content-addressed reuse.
     *
     * @param  array<string, mixed>  $voiceConfig
     * @return array{base64: ?string, text: ?string, fingerprint: ?string}
     */
    private function referenceAudio(array $voiceConfig): array
    {
        $disk = $voiceConfig['reference_disk'] ?? null;
        $path = $voiceConfig['reference_path'] ?? null;

        if (! is_string($disk) || ! is_string($path) || trim($path) === '') {
            return ['base64' => null, 'text' => null, 'fingerprint' => null];
        }

        $storage = Storage::disk($disk);

        if (! $storage->exists($path)) {
            throw new ProviderConfigurationException(sprintf(
                'The custom voice reference audio is missing from storage (path: %s). Re-upload the voice sample.',
                $path,
            ));
        }

        $bytes = $storage->get($path);

        if (! is_string($bytes) || $bytes === '' || ! AudioMagic::isWav($bytes)) {
            throw new ProviderConfigurationException(
                'The custom voice reference audio is not a valid WAV file. Re-upload the voice sample as WAV.',
            );
        }

        $text = $voiceConfig['reference_text'] ?? null;

        return [
            'base64' => base64_encode($bytes),
            'text' => is_string($text) && trim($text) !== '' ? trim($text) : null,
            'fingerprint' => hash('sha256', $bytes),
        ];
    }

    /**
     * @param  array<string, mixed>  $voiceConfig
     */
    private function cfgValue(array $voiceConfig): float
    {
        $cfg = $voiceConfig['cfg'] ?? null;

        if (is_numeric($cfg)) {
            return min(6.0, max(1.0, (float) $cfg));
        }

        return (float) config('local_ai.voxcpm2.defaults.cfg_value', 2.0);
    }

    /**
     * Speaking-speed multiplier over the model's natural pace anchor.
     * VoxCPM2 has no native speed control — the helper service applies a
     * pitch-preserving time stretch toward (natural anchor × speed), so the
     * factor is clamped to an intelligibility-safe window (0.75–1.5;
     * the Studio presets are 0.90/1.00/1.10/1.20). An explicit character
     * speed beats the preset default (preset_speed).
     *
     * @param  array<string, mixed>  $voiceConfig
     */
    private function speed(array $voiceConfig): float
    {
        $speed = $voiceConfig['speed'] ?? $voiceConfig['preset_speed'] ?? null;

        if (is_numeric($speed)) {
            return min(1.5, max(0.75, (float) $speed));
        }

        return 1.0;
    }

    /**
     * @param  array<string, mixed>  $voiceConfig
     */
    private function timesteps(array $voiceConfig): int
    {
        $timesteps = $voiceConfig['timesteps'] ?? null;

        if (is_numeric($timesteps)) {
            return min(
                (int) config('local_ai.voxcpm2.limits.max_timesteps', 100),
                max(1, (int) $timesteps),
            );
        }

        return (int) config('local_ai.voxcpm2.defaults.inference_timesteps', 10);
    }

    private function assertConfigured(): void
    {
        if (! (bool) config('local_ai.voxcpm2.enabled', true)) {
            throw new ProviderConfigurationException(
                'The local VoxCPM2 TTS service is disabled. Enable it via VOXCPM2_ENABLED in your .env or pick another TTS provider.',
            );
        }
    }

    private function serviceUrl(): string
    {
        $configured = $this->resolved?->settings?->config['service_url'] ?? null;

        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }

        return rtrim((string) config('local_ai.voxcpm2.service_url', 'http://127.0.0.1:7902'), '/');
    }

    private function resolvedModel(): string
    {
        $settings = $this->resolved?->settings;

        if ($settings !== null && $settings->provider === 'voxcpm2'
            && is_string($settings->config['model'] ?? null) && trim($settings->config['model']) !== '') {
            return trim($settings->config['model']);
        }

        return 'openbmb/VoxCPM2';
    }

    private function timeoutSeconds(): int
    {
        $configured = $this->resolved?->settings?->config['timeout_seconds'] ?? null;

        if (is_int($configured) && $configured > 0) {
            return $configured;
        }

        return max(5, (int) config('local_ai.http.timeout_seconds', 600));
    }
}
