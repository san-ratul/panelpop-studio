<?php

namespace App\AI\Providers\ComfyUi;

use App\AI\Contracts\ConfigurableProvider;
use App\AI\Contracts\VideoProvider;
use App\AI\Contracts\VideoProviderCapabilities;
use App\AI\Contracts\VideoTaskHandle;
use App\AI\Contracts\VideoTaskStatus;
use App\AI\Exceptions\ProviderConfigurationException;
use App\AI\Exceptions\ProviderRequestException;
use App\AI\Inputs\SceneAnimationBrief;
use App\AI\LocalAi\LocalAiClient;
use App\AI\LocalAi\LocalAiException;
use App\AI\ResolvedProvider;
use App\AI\Results\AnimatedScene;
use App\AI\Support\ImageMagic;
use App\AI\Support\SecretRedactor;
use App\Services\Gpu\GpuResourceManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Local ComfyUI adapter for Wan 2.2 TI2V-5B image-to-video, driven through
 * the ComfyUI HTTP API (127.0.0.1:8188, ComfyUI Desktop 0.48+):
 *
 * - Create:  POST /upload/image (start frame, overwrite) then POST /prompt
 *   with the Wan 2.2 TI2V-5B API-format graph (UNETLoader → ModelSamplingSD3
 *   → KSampler → VAEDecode → CreateVideo → SaveVideo, matching the official
 *   ComfyUI template video_wan2_2_5B_ti2v) → {prompt_id}.
 * - Poll:    GET /history/{prompt_id} — free status calls.
 * - Output:  GET /view?filename=…&subfolder=…&type=output (local delivery —
 *   no auth headers ever sent).
 *
 * VERIFIED working parameters (real generation on this machine): 832x480
 * landscape (and 480x832 portrait by symmetry), 49 frames at 24 FPS, KSampler
 * uni_pc/simple steps 20 cfg 5, ModelSamplingSD3 shift 8, length = 4n+1
 * frames. Capabilities: silent clip (no native audio; dialogue stays on the
 * TTS overlay track), lip_sync 'none', duration limited by the verified
 * max_frames (longer scenes are covered by the render's hold-last-frame
 * padding — no unsupported duration is ever requested).
 */
final class ComfyUiVideoProvider implements ConfigurableProvider, VideoProvider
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

    public function createSceneTask(SceneAnimationBrief $brief): VideoTaskHandle
    {
        $this->assertConfigured();

        $imageFile = $this->uploadStartImage($brief);
        $graph = $this->buildGraph($imageFile, $brief);

        // Serialize GPU inference across MOSS / Wan / VoxCPM2.
        $response = $this->gpu->run('comfyui-wan', function () use ($graph): object {
            $result = $this->local->postJson($this->serviceUrl(), 'prompt', [
                'prompt' => $graph,
                'client_id' => 'panelpop-'.Str::ulid(),
            ], $this->timeoutSeconds());

            if ($result->status() === 400) {
                $message = is_string($result->json('node_errors')) ? $result->json('node_errors') : json_encode($result->json());
                throw LocalAiException::service(LocalAiException::sanitize('ComfyUI rejected the Wan workflow: '.substr((string) $message, 0, 400)), 400);
            }

            if (! $result->successful()) {
                throw LocalAiException::service(LocalAiException::sanitize(sprintf(
                    'ComfyUI returned HTTP %d while queueing the workflow.',
                    $result->status(),
                )), $result->status());
            }

            return $result;
        });

        $promptId = $response->json('prompt_id');

        if (! is_string($promptId) || $promptId === '') {
            throw new ProviderRequestException('The ComfyUI response contained no prompt_id.');
        }

        return new VideoTaskHandle($promptId);
    }

    public function pollSceneTask(VideoTaskHandle $handle): VideoTaskStatus
    {
        $response = $this->local->getJson($this->serviceUrl(), 'history/'.rawurlencode($handle->remoteId), $this->pollRequestTimeoutSeconds());

        if ($response->status() === 404) {
            // Not visible in history yet → still queued.
            return new VideoTaskStatus(state: 'queued', progressPercent: 0);
        }

        if (! $response->successful()) {
            throw LocalAiException::service(LocalAiException::sanitize(sprintf(
                'ComfyUI returned HTTP %d on the status poll.',
                $response->status(),
            )), $response->status());
        }

        $history = $response->json();

        if (! is_array($history)) {
            throw new ProviderRequestException('The ComfyUI history response was not a JSON object.');
        }

        // The history endpoint returns {prompt_id: {status: {...}, outputs: {...}}} or {}.
        $entry = is_array($history) ? ($history[$handle->remoteId] ?? null) : null;

        if (! is_array($entry)) {
            return new VideoTaskStatus(state: 'queued', progressPercent: 0);
        }

        $status = $entry['status'] ?? [];
        $status = is_array($status) ? $status : [];

        $completed = filter_var($status['status_str'] ?? 'queued', FILTER_VALIDATE_BOOLEAN);
        $completedFlag = $status['completed'] ?? null;

        $statusLabel = is_string($status['status_str'] ?? null) ? strtolower((string) $status['status_str']) : '';

        if ($completedFlag === false || $statusLabel === 'error') {
            $messages = $status['messages'] ?? [];
            $detail = $this->failureDetail($messages);

            return new VideoTaskStatus(
                state: 'failed',
                progressPercent: 0,
                failureReason: LocalAiException::sanitize('The ComfyUI workflow failed'.($detail !== '' ? (': '.$detail) : '.')),
            );
        }

        if ($completedFlag === true || $statusLabel === 'success') {
            $urls = $this->outputUrls($entry['outputs'] ?? []);

            if ($urls === []) {
                return new VideoTaskStatus(
                    state: 'failed',
                    progressPercent: 0,
                    failureReason: 'The ComfyUI workflow completed but produced no SaveVideo output file.',
                );
            }

            return new VideoTaskStatus(state: 'succeeded', progressPercent: 100, outputUrls: $urls);
        }

        return new VideoTaskStatus(state: 'running', progressPercent: 50);
    }

    public function capabilities(): VideoProviderCapabilities
    {
        $maxFrames = max(5, (int) config('local_ai.comfyui.limits.max_frames', 49));
        $fps = max(1, (int) config('local_ai.comfyui.defaults.fps', 24));
        $maxSeconds = (int) floor($maxFrames / $fps);

        return new VideoProviderCapabilities(
            supportsReferenceImage: true,
            supportsNativeAudio: false,
            lipSync: 'none',
            supportedDurations: [max(1, $maxSeconds)],
            notes: sprintf(
                'Local Wan 2.2 TI2V-5B via ComfyUI: silent clip (no native audio — dialogue stays on the TTS overlay), verified %d frames @ %d FPS (%d s max per generation; the render holds the last frame for longer scenes).',
                $maxFrames,
                $fps,
                $maxSeconds,
            ),
        );
    }

    public function animateScene(SceneAnimationBrief $brief): AnimatedScene
    {
        unset($brief);

        throw new ProviderRequestException(
            'animateScene() is not supported by the ComfyUI adapter — workflows are asynchronous; use createSceneTask()/pollSceneTask().',
        );
    }

    public function downloadContent(string $url): string
    {
        // Local delivery host (127.0.0.1 /view) — never send auth headers.
        $response = app(Factory::class)
            ->timeout($this->timeoutSeconds())
            ->get($url);

        if (! $response->successful()) {
            throw new ProviderRequestException(sprintf(
                'The ComfyUI clip download returned HTTP %d.',
                $response->status(),
            ));
        }

        $bytes = $response->body();

        if (! is_string($bytes) || $bytes === '' || ! str_contains(substr($bytes, 4, 4), 'ftyp')) {
            throw new ProviderRequestException('The downloaded ComfyUI clip is empty or not an MP4 stream.');
        }

        return $bytes;
    }

    // ------------------------------------------------------------------

    /**
     * Uploads the scene's start frame to ComfyUI's input directory
     * (POST /upload/image, overwrite=true) and returns the stored filename.
     */
    private function uploadStartImage(SceneAnimationBrief $brief): string
    {
        $disk = Storage::disk($brief->imageDisk);

        if (! $disk->exists($brief->imagePath)) {
            throw new ProviderConfigurationException(sprintf(
                'The scene image is missing from storage (path: %s). Generate the scene image first.',
                $brief->imagePath,
            ));
        }

        $bytes = $disk->get($brief->imagePath);

        if (! is_string($bytes) || $bytes === '' || ! ImageMagic::isImage($bytes)) {
            throw new ProviderConfigurationException('The scene image on disk is not a decodable image. Regenerate the scene image first.');
        }

        $filename = 'panelpop-'.Str::ulid().'.png';

        try {
            $response = Http::baseUrl($this->serviceUrl())
                ->timeout($this->timeoutSeconds())
                ->attach('image', $bytes, $filename, ['Content-Type' => 'image/png'])
                ->attach('overwrite', 'true', '', ['Content-Type' => 'text/plain'])
                ->attach('type', 'input', '', ['Content-Type' => 'text/plain'])
                ->post('upload/image');
        } catch (ConnectionException $exception) {
            throw new ProviderRequestException('The scene image upload to ComfyUI failed: '.$exception->getMessage());
        }

        if ($response->successful() && ($response->json('name') === null || $response->json('error') !== null)) {
            throw new ProviderRequestException('The ComfyUI image upload was rejected: '.substr((string) $response->json('error'), 0, 300));
        }

        if (! $response->successful()) {
            throw new ProviderRequestException(sprintf(
                'The ComfyUI image upload returned HTTP %d.',
                $response->status(),
            ));
        }

        $name = $response->json('name');

        return is_string($name) && $name !== '' ? $name : $filename;
    }

    /**
     * Builds the API-format Wan 2.2 TI2V-5B graph (the official ComfyUI
     * template, parameterised for this scene).
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildGraph(string $imageFile, SceneAnimationBrief $brief): array
    {
        $nodes = (array) config('local_ai.comfyui.nodes');
        $models = (array) config('local_ai.comfyui.models');
        $defaults = (array) config('local_ai.comfyui.defaults');

        [$width, $height] = $this->dimensions($brief);
        $frames = $this->framesFor($brief->durationSeconds);

        $positive = $this->motionPrompt($brief);
        $negative = '色调艳丽，过曝，静态，细节模糊不清，字幕，风格，作品，画作，画面，静止，整体发灰，最差质量，低质量，JPEG压缩残留，丑陋的，残缺的，多余的手指，画得不好的手部，画得不好的脸部，畸形的，毁容的，形态畸形的肢体，手指融合，静止不动的画面，杂乱的背景，三条腿，背景很多斑点，飘';

        $seed = $defaults['seed'] ?? 42;
        $steps = min((int) ($defaults['steps'] ?? 20), (int) config('local_ai.comfyui.limits.max_steps', 50));
        $cfg = (float) ($defaults['cfg'] ?? 5.0);
        $fps = (int) ($defaults['fps'] ?? 24);

        $n = (string) ($nodes['loader'] ?? 'panelpop_loader');

        return [
            $n => ['class_type' => 'UNETLoader', 'inputs' => [
                'unet_name' => (string) ($models['diffusion'] ?? 'wan2.2_ti2v_5B_fp16.safetensors'),
                'weight_dtype' => 'default',
            ]],
            (string) ($nodes['clip'] ?? 'panelpop_clip') => ['class_type' => 'CLIPLoader', 'inputs' => [
                'clip_name' => (string) ($models['text_encoder'] ?? 'umt5_xxl_fp8_e4m3fn_scaled.safetensors'),
                'type' => 'wan',
                'device' => 'default',
            ]],
            (string) ($nodes['vae'] ?? 'panelpop_vae') => ['class_type' => 'VAELoader', 'inputs' => [
                'vae_name' => (string) ($models['vae'] ?? 'wan2.2_vae.safetensors'),
            ]],
            (string) ($nodes['positive'] ?? 'panelpop_positive') => ['class_type' => 'CLIPTextEncode', 'inputs' => [
                'text' => $positive,
                'clip' => [(string) ($nodes['clip'] ?? 'panelpop_clip'), 0],
            ]],
            (string) ($nodes['negative'] ?? 'panelpop_negative') => ['class_type' => 'CLIPTextEncode', 'inputs' => [
                'text' => $negative,
                'clip' => [(string) ($nodes['clip'] ?? 'panelpop_clip'), 0],
            ]],
            (string) ($nodes['start_image'] ?? 'panelpop_start_image') => ['class_type' => 'LoadImage', 'inputs' => [
                'image' => $imageFile,
                'upload' => null,
            ]],
            (string) ($nodes['latent'] ?? 'panelpop_latent') => ['class_type' => 'Wan22ImageToVideoLatent', 'inputs' => [
                'vae' => [(string) ($nodes['vae'] ?? 'panelpop_vae'), 0],
                'width' => $width,
                'height' => $height,
                'length' => $frames,
                'batch_size' => 1,
                'start_image' => [(string) ($nodes['start_image'] ?? 'panelpop_start_image'), 0],
            ]],
            'panelpop_sampling' => ['class_type' => 'ModelSamplingSD3', 'inputs' => [
                'model' => [$n, 0],
                'shift' => 8.0,
            ]],
            (string) ($nodes['sampler'] ?? 'panelpop_sampler') => ['class_type' => 'KSampler', 'inputs' => [
                'seed' => (int) $seed,
                'steps' => $steps,
                'cfg' => $cfg,
                'sampler_name' => 'uni_pc',
                'scheduler' => 'simple',
                'denoise' => 1.0,
                'model' => ['panelpop_sampling', 0],
                'positive' => [(string) ($nodes['positive'] ?? 'panelpop_positive'), 0],
                'negative' => [(string) ($nodes['negative'] ?? 'panelpop_negative'), 0],
                'latent_image' => [(string) ($nodes['latent'] ?? 'panelpop_latent'), 0],
            ]],
            'panelpop_decode' => ['class_type' => 'VAEDecode', 'inputs' => [
                'samples' => [(string) ($nodes['sampler'] ?? 'panelpop_sampler'), 0],
                'vae' => [(string) ($nodes['vae'] ?? 'panelpop_vae'), 0],
            ]],
            'panelpop_create_video' => ['class_type' => 'CreateVideo', 'inputs' => [
                'images' => ['panelpop_decode', 0],
                'fps' => $fps,
                'audio' => null,
            ]],
            (string) ($nodes['save'] ?? 'panelpop_save') => ['class_type' => 'SaveVideo', 'inputs' => [
                'video' => ['panelpop_create_video', 0],
                'filename_prefix' => 'panelpop/scene',
                'format' => 'mp4',
                'codec' => 'h264',
                'quality' => 90,
            ]],
        ];
    }

    /**
     * Motion prompt: the scene's still-image prompt plus the planned motion
     * cues (action/camera/environment/emotion), clipped to a safe length.
     */
    private function motionPrompt(SceneAnimationBrief $brief): string
    {
        $parts = [];

        $base = trim($brief->action !== '' ? $brief->action : $brief->imagePrompt);

        if ($base === '') {
            $base = 'Smooth cartoon motion continuing from the still image.';
        }

        $parts[] = $base;

        if ($brief->camera !== '') {
            $parts[] = 'Camera: '.$brief->camera;
        }

        if ($brief->environment !== '') {
            $parts[] = 'Environment: '.$brief->environment;
        }

        if ($brief->emotion !== null && $brief->emotion !== '') {
            $parts[] = 'Mood: '.$brief->emotion;
        }

        $parts[] = 'Simple 2D cartoon animation. Smooth consistent character motion, keep the same character design as the first frame.';

        return mb_substr(implode('. ', $parts), 0, 4000);
    }

    /**
     * Verified 16-multiple frame geometry: portrait 480x832 for the 9:16
     * product target (the render crops/scales to 1080x1920), landscape
     * 832x480 for anything else.
     *
     * @return array{0: int, 1: int}
     */
    private function dimensions(SceneAnimationBrief $brief): array
    {
        $defaults = (array) config('local_ai.comfyui.defaults');

        $landscapeWidth = (int) ($defaults['width'] ?? 832);
        $landscapeHeight = (int) ($defaults['height'] ?? 480);

        return $brief->aspectRatio === '9:16'
            ? [$landscapeHeight, $landscapeWidth]
            : [$landscapeWidth, $landscapeHeight];
    }

    /**
     * Frame count: 4n+1 frames at 24 FPS (verified constraint), never above
     * the verified max. Longer scenes hold the last frame in the render.
     */
    private function framesFor(float $durationSeconds): int
    {
        $fps = max(1, (int) config('local_ai.comfyui.defaults.fps', 24));
        $maxFrames = max(5, (int) config('local_ai.comfyui.limits.max_frames', 49));

        $wanted = (int) ceil(max(1.0, $durationSeconds) * $fps);
        $clamped = min($maxFrames, max(5, $wanted));

        // length must be 4n+1 for Wan2.2 TI2V-5B.
        return ((int) floor(($clamped - 1) / 4)) * 4 + 1;
    }

    /**
     * Extracts the SaveVideo output file and builds the local /view URL.
     *
     * @return list<string>
     */
    private function outputUrls(mixed $outputs): array
    {
        if (! is_array($outputs)) {
            return [];
        }

        $urls = [];
        $saveNode = (string) config('local_ai.comfyui.nodes.save', 'panelpop_save');

        foreach ($outputs as $nodeId => $result) {
            if (! is_array($result)) {
                continue;
            }

            $videos = $result['videos'] ?? $result['images'] ?? null;

            if (! is_array($videos)) {
                continue;
            }

            foreach ($videos as $video) {
                if (! is_array($video) || ! is_string($video['filename'] ?? null)) {
                    continue;
                }

                $filename = $video['filename'];
                $subfolder = is_string($video['subfolder'] ?? null) ? $video['subfolder'] : '';
                $type = is_string($video['type'] ?? null) ? $video['type'] : 'output';

                $urls[] = sprintf(
                    '%s/view?filename=%s&subfolder=%s&type=%s&node=%s',
                    $this->serviceUrl(),
                    rawurlencode($filename),
                    rawurlencode($subfolder),
                    rawurlencode($type),
                    rawurlencode(is_string($nodeId) ? $nodeId : $saveNode),
                );
            }
        }

        return $urls;
    }

    private function failureDetail(mixed $messages): string
    {
        if (! is_array($messages)) {
            return '';
        }

        $detail = [];

        foreach ($messages as $message) {
            if (! is_array($message) || ! isset($message[0]) || ! is_array($message[1] ?? null)) {
                continue;
            }

            if ($message[0] !== 'execution_error') {
                continue;
            }

            $body = $message[1];

            if (is_string($body['exception_message'] ?? null)) {
                $detail[] = sprintf('%s: %s', $body['node_type'] ?? 'node', $body['exception_message']);
            } elseif (is_string($body['exception_type'] ?? null)) {
                $detail[] = sprintf('%s: %s', $body['node_type'] ?? 'node', $body['exception_type']);
            }
        }

        return mb_substr(SecretRedactor::message(implode('; ', $detail)), 0, 400);
    }

    private function assertConfigured(): void
    {
        if (! (bool) config('local_ai.comfyui.enabled', true)) {
            throw new ProviderConfigurationException(
                'The local ComfyUI service is disabled. Enable it via COMFYUI_ENABLED in your .env or pick another video provider.',
            );
        }
    }

    private function serviceUrl(): string
    {
        $configured = $this->resolved?->settings?->config['service_url'] ?? null;

        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }

        return rtrim((string) config('local_ai.comfyui.service_url', 'http://127.0.0.1:8188'), '/');
    }

    private function timeoutSeconds(): int
    {
        $configured = $this->resolved?->settings?->config['timeout_seconds'] ?? null;

        if (is_int($configured) && $configured > 0) {
            return $configured;
        }

        return max(5, (int) config('local_ai.http.timeout_seconds', 600));
    }

    private function pollRequestTimeoutSeconds(): int
    {
        return max(2, (int) config('local_ai.http.health_timeout_seconds', 5));
    }
}
