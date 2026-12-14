<?php

namespace App\AI\Providers\Moss;

use App\AI\Contracts\ConfigurableProvider;
use App\AI\Contracts\GenerativeImageProvider;
use App\AI\Contracts\ImageGenerationCapabilities;
use App\AI\Exceptions\ProviderConfigurationException;
use App\AI\Exceptions\ProviderRequestException;
use App\AI\Inputs\CharacterBrief;
use App\AI\Inputs\ImageGenerationInput;
use App\AI\Inputs\SceneBrief;
use App\AI\LocalAi\LocalAiClient;
use App\AI\LocalAi\LocalAiException;
use App\AI\Prompts\ImagePromptBuilder;
use App\AI\ResolvedProvider;
use App\AI\Results\ImageResult;
use App\AI\Support\ImageMagic;
use App\AI\Support\RequestFingerprint;
use App\Services\Gpu\GpuResourceManager;
use Illuminate\Support\Facades\Storage;

/**
 * Local MOSS-Image-SFT adapter (RTX 4070 workstation) through the small
 * helper HTTP service (local_ai/moss_service.py) wrapping the project's
 * own inference_runtime.load_pipeline / MOSSImagePipeline — the same direct
 * Python API the generate.py script uses, kept loaded between requests.
 *
 * VERIFIED pipeline capabilities (MOSSImagePipeline.__call__, diffusers
 * custom pipeline): width/height, num_inference_steps, guidance_scale,
 * negative_prompt, num_images_per_prompt, generator seed. NO image-to-image,
 * NO inpainting/outpainting, NO reference-image conditioning — those studio
 * controls are disabled for this provider (capabilities below).
 */
final class MossImageProvider implements ConfigurableProvider, GenerativeImageProvider
{
    private ?ResolvedProvider $resolved = null;

    public function __construct(
        private readonly LocalAiClient $local,
        private readonly ImagePromptBuilder $prompts,
        private readonly GpuResourceManager $gpu,
    ) {}

    public function configure(ResolvedProvider $provider): void
    {
        $this->resolved = $provider;
    }

    public function imageCapabilities(): ImageGenerationCapabilities
    {
        $limits = config('local_ai.moss.limits');

        return new ImageGenerationCapabilities(
            negativePrompt: true,
            steps: true,
            guidance: true,
            seed: true,
            referenceImage: false,
            denoisingStrength: false,
            inpainting: false,
            outpainting: false,
            batch: true,
            minWidth: 256,
            maxWidth: (int) ($limits['max_width'] ?? 1536),
            minHeight: 256,
            maxHeight: (int) ($limits['max_height'] ?? 1536),
            minSteps: 1,
            maxSteps: (int) ($limits['max_steps'] ?? 100),
            minGuidance: 1.0,
            maxGuidance: 10.0,
            generationMode: 'text',
            notes: 'Local MOSS-Image-SFT on a single RTX 4070. Text-to-image only: no image-to-image, inpainting or reference-image conditioning in the model pipeline.',
        );
    }

    public function generateCharacterReference(CharacterBrief $character, string $style, ?string $promptOverride = null): ImageResult
    {
        $defaults = $this->generationDefaults();

        return $this->generateImage(new ImageGenerationInput(
            prompt: $promptOverride ?? $this->prompts->characterReferencePrompt($character, $style),
            width: $defaults['width'],
            height: $defaults['height'],
            steps: $defaults['steps'],
            guidance: $defaults['guidance'],
            kind: 'character_reference',
        ));
    }

    public function generateSceneImage(SceneBrief $scene, array $characterReferences, ?string $promptOverride = null): ImageResult
    {
        $defaults = $this->generationDefaults();

        return $this->generateImage(new ImageGenerationInput(
            prompt: $promptOverride ?? $this->prompts->scenePrompt($scene, $characterReferences),
            width: $defaults['width'],
            height: $defaults['height'],
            steps: $defaults['steps'],
            guidance: $defaults['guidance'],
            kind: 'scene_image',
        ));
    }

    public function generateImage(ImageGenerationInput $input): ImageResult
    {
        $this->assertConfigured();

        $input = $this->validated($input);
        $model = $this->resolvedModel();

        $body = [
            'prompt' => $input->prompt,
            'negative_prompt' => $input->negativePrompt ?? '',
            'width' => $input->width,
            'height' => $input->height,
            'steps' => $input->steps,
            'guidance' => $input->guidance,
            'num_images' => $input->numImages,
            'seed' => $input->seed,
        ];

        // Serialize GPU inference: only one MOSS/Wan/VoxCPM2 job runs at a
        // time on the 12 GB card.
        return $this->gpu->run('moss-image', function () use ($input, $model, $body): ImageResult {
            $response = $this->local->postJson(
                $this->serviceUrl(),
                'generate',
                $body,
                $this->timeoutSeconds(),
            );

            if ($response->status() === 422 || $response->status() === 400) {
                $message = is_string($response->json('error')) ? $response->json('error') : 'The MOSS service rejected the generation request.';
                throw LocalAiException::service(LocalAiException::sanitize($message), $response->status());
            }

            if (! $response->successful()) {
                throw LocalAiException::service(LocalAiException::sanitize(sprintf(
                    'The MOSS service returned HTTP %d while generating.',
                    $response->status(),
                )), $response->status());
            }

            $file = $response->json('file');

            if (! is_string($file) || trim($file) === '') {
                throw new ProviderRequestException('The MOSS service did not return a generated image file.');
            }

            $bytesResponse = $this->local->getFile($this->serviceUrl(), 'file/'.rawurlencode($file), $this->timeoutSeconds());

            if (! $bytesResponse->successful()) {
                throw LocalAiException::service('The generated MOSS image could not be downloaded from the service.');
            }

            $bytes = $bytesResponse->body();

            if (! is_string($bytes) || $bytes === '' || ! ImageMagic::isImage($bytes)) {
                throw new ProviderRequestException('The MOSS service returned data that is not a decodable image.');
            }

            $info = getimagesizefromstring($bytes);

            if ($info === false) {
                throw new ProviderRequestException('The MOSS service returned an image that could not be inspected.');
            }

            $fingerprint = RequestFingerprint::generate('moss', $model, $body);

            $disk = (string) config('ai.artifact_disk');
            $path = sprintf('moss/image/%s/%s.png', $input->kind, $fingerprint);

            Storage::disk($disk)->put($path, $bytes);

            return new ImageResult(
                disk: $disk,
                path: $path,
                mime: (string) ($info['mime'] ?? 'image/png'),
                sizeBytes: strlen($bytes),
                width: (int) ($response->json('width') ?: $info[0]),
                height: (int) ($response->json('height') ?: $info[1]),
                usage: null,
                costActual: 0.0,
                meta: [
                    'provider' => 'moss',
                    'model' => $model,
                    'kind' => $input->kind,
                    'prompt' => $input->prompt,
                    'negative_prompt' => $input->negativePrompt,
                    'width' => $input->width,
                    'height' => $input->height,
                    'steps' => $input->steps,
                    'guidance' => $input->guidance,
                    'seed' => $input->seed,
                    'num_images' => $input->numImages,
                    'inference_mode' => 'local_gpu',
                    'generation_seconds' => $response->json('generation_seconds'),
                ],
            );
        });
    }

    private function validated(ImageGenerationInput $input): ImageGenerationInput
    {
        $caps = $this->imageCapabilities();

        $width = min($caps->maxWidth, max($caps->minWidth, $input->width));
        $height = min($caps->maxHeight, max($caps->minHeight, $input->height));
        $steps = min($caps->maxSteps, max($caps->minSteps, $input->steps));
        $guidance = min($caps->maxGuidance, max($caps->minGuidance, $input->guidance));
        $numImages = $caps->batch ? min(4, max(1, $input->numImages)) : 1;

        $seed = $input->seed !== null ? max(0, $input->seed) : null;

        if (! $caps->negativePrompt && $input->negativePrompt !== null) {
            throw new ProviderConfigurationException('The MOSS pipeline metadata reports no negative-prompt support; the negative prompt was not requested.');
        }

        return new ImageGenerationInput(
            prompt: $input->prompt,
            negativePrompt: $input->negativePrompt,
            width: $width,
            height: $height,
            steps: $steps,
            guidance: $guidance,
            seed: $seed,
            numImages: $numImages,
            kind: $input->kind,
        );
    }

    private function generationDefaults(): array
    {
        $defaults = config('local_ai.moss.defaults');

        return [
            'width' => (int) ($defaults['width'] ?? 1024),
            'height' => (int) ($defaults['height'] ?? 1024),
            'steps' => (int) ($defaults['steps'] ?? 30),
            'guidance' => (float) ($defaults['guidance'] ?? 3.0),
        ];
    }

    private function assertConfigured(): void
    {
        if (! (bool) config('local_ai.moss.enabled', true)) {
            throw new ProviderConfigurationException(
                'The local MOSS image service is disabled. Enable it via MOSS_ENABLED in your .env or pick another image provider.',
            );
        }
    }

    private function serviceUrl(): string
    {
        $configured = $this->resolved?->settings?->config['service_url'] ?? null;

        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }

        return rtrim((string) config('local_ai.moss.service_url', 'http://127.0.0.1:7901'), '/');
    }

    private function resolvedModel(): string
    {
        // Only trust the resolved model when it comes from a MOSS-specific
        // settings row — a capability-default (cloud) model id must never
        // leak into local provider metadata.
        $settings = $this->resolved?->settings;

        if ($settings !== null && $settings->provider === 'moss'
            && is_string($settings->config['model'] ?? null) && trim($settings->config['model']) !== '') {
            return trim($settings->config['model']);
        }

        return 'MOSS-Image-SFT';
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
