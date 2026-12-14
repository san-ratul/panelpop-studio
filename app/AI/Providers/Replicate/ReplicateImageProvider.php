<?php

namespace App\AI\Providers\Replicate;

use App\AI\Contracts\ConfigurableProvider;
use App\AI\Contracts\GenerativeImageProvider;
use App\AI\Contracts\ImageGenerationCapabilities;
use App\AI\Contracts\ImageProvider;
use App\AI\Exceptions\ProviderConfigurationException;
use App\AI\Exceptions\ProviderRequestException;
use App\AI\Http\ProviderHttpClient;
use App\AI\Inputs\CharacterBrief;
use App\AI\Inputs\ImageGenerationInput;
use App\AI\Inputs\SceneBrief;
use App\AI\Prompts\ImagePromptBuilder;
use App\AI\ResolvedProvider;
use App\AI\Results\ImageResult;
use App\AI\Support\RequestFingerprint;
use App\AI\Support\SecretRedactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/**
 * Replicate hosted image adapter (budget cartoon-still tier — PARITY-GATED,
 * see COST_MANAGEMENT.md):
 *
 * - Create: POST {base}/predictions with a pinned catalog version and input
 *   {prompt, aspect_ratio, output_format} using sync mode (`Prefer: wait`);
 *   still-processing predictions are polled with a hard ceiling — the same
 *   two-phase discipline as the speech adapter.
 * - Character consistency is PROMPT-ANCHORED: reference images are NOT sent
 *   (this adapter has no reference-image editing endpoint). The composed
 *   prompt embeds each character's exact style anchors instead, and the
 *   scene prompt explicitly says to follow those anchors. OpenAI's
 *   images/edits adapter remains the stronger-consistency default; switch
 *   IMAGE_PROVIDER only after the blind side-by-side gate passes.
 * - The model version must be PINNED in config (ai.replicate.image.version)
 *   — an empty pin is refused so the adapter can never guess a version, and
 *   the verified per-image rate must exist before paid generation is priced.
 * - Output: one image URL — DELETED after ~1 hour (official data-retention
 *   doc), so the bytes are downloaded immediately and persisted on the
 *   artifact disk.
 */
final class ReplicateImageProvider implements ConfigurableProvider, GenerativeImageProvider, ImageProvider
{
    private ?ResolvedProvider $resolved = null;

    public function __construct(
        private readonly ImagePromptBuilder $prompts,
        private readonly ProviderHttpClient $client,
    ) {}

    public function configure(ResolvedProvider $provider): void
    {
        $this->resolved = $provider;
    }

    public function generateCharacterReference(CharacterBrief $character, string $style, ?string $promptOverride = null): ImageResult
    {
        return $this->generate(
            prompt: $promptOverride ?? $this->prompts->characterReferencePrompt($character, $style),
            kind: 'character_reference',
        );
    }

    public function generateSceneImage(SceneBrief $scene, array $characterReferences, ?string $promptOverride = null): ImageResult
    {
        return $this->generate(
            prompt: $promptOverride ?? $this->prompts->scenePrompt($scene, $characterReferences, referenceImagesAttached: false),
            kind: 'scene_image',
        );
    }

    /**
     * Freeform Image-Generation-Studio generation: the prompt is sent
     * verbatim; the aspect ratio is picked from the requested width/height
     * (the model's documented enum: 1:1 | 16:9 | 9:16 | 4:3 | 3:4). No
     * negative prompt, steps or guidance exist in this model's schema — the
     * studio hides those controls (imageCapabilities below).
     */
    public function generateImage(ImageGenerationInput $input): ImageResult
    {
        $model = $this->model();
        $format = $this->outputFormat();
        $aspectRatio = $this->studioAspectRatio($input->width, $input->height);

        $prediction = $this->createPrediction($input2 = [
            'prompt' => $input->prompt,
            'aspect_ratio' => $aspectRatio,
            'output_format' => $format,
        ]);

        $prediction = $this->resolveTerminal($prediction);

        $output = $prediction['output'] ?? null;
        $url = null;

        if (is_string($output) && $output !== '') {
            $url = $output;
        } elseif (is_array($output)) {
            $first = array_values(array_filter($output, is_string(...)))[0] ?? null;
            $url = is_string($first) && $first !== '' ? $first : null;
        }

        if ($url === null) {
            throw new ProviderRequestException('The Replicate image prediction ended without an image output URL.');
        }

        return $this->resultFrom($url, $input->prompt, $input->kind, $model, $aspectRatio, $format, $input2);
    }

    public function imageCapabilities(): ImageGenerationCapabilities
    {
        return new ImageGenerationCapabilities(
            negativePrompt: false,
            steps: false,
            guidance: false,
            seed: false,
            referenceImage: false,
            denoisingStrength: false,
            inpainting: false,
            outpainting: false,
            batch: false,
            generationMode: 'text',
            notes: 'Hosted flux-schnell tier: prompt + aspect ratio + output format. No negative prompt, steps, guidance or seed in the documented schema.',
        );
    }

    /**
     * Maps width/height to the model's documented aspect-ratio enum.
     */
    private function studioAspectRatio(int $width, int $height): string
    {
        if ($width === $height) {
            return '1:1';
        }

        return $width > $height ? '16:9' : '9:16';
    }

    // ------------------------------------------------------------------

    private function generate(string $prompt, string $kind): ImageResult
    {
        $model = $this->model();
        $aspectRatio = $this->aspectRatio($kind);
        $format = $this->outputFormat();

        $prediction = $this->createPrediction($input = [
            'prompt' => $prompt,
            'aspect_ratio' => $aspectRatio,
            'output_format' => $format,
        ]);

        $prediction = $this->resolveTerminal($prediction);

        $output = $prediction['output'] ?? null;
        $url = null;

        if (is_string($output) && $output !== '') {
            $url = $output;
        } elseif (is_array($output)) {
            $first = array_values(array_filter($output, is_string(...)))[0] ?? null;
            $url = is_string($first) && $first !== '' ? $first : null;
        }

        if ($url === null) {
            throw new ProviderRequestException('The Replicate image prediction ended without an image output URL.');
        }

        return $this->resultFrom($url, $prompt, $kind, $model, $aspectRatio, $format, $input);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function createPrediction(array $input): array
    {
        $version = (string) config('ai.replicate.image.version');

        if ($version === '') {
            throw new ProviderConfigurationException(
                'The Replicate image model version is not pinned in the catalog (ai.replicate.image.version). Run the verification/parity gate first, pin the verified version, then retry — refusing to guess.',
            );
        }

        $pending = $this->pendingRequest()
            ->withHeaders(['Prefer' => 'wait='.(int) config('ai.replicate.image.sync_wait_seconds', 60)]);

        try {
            $response = $pending->post('predictions', [
                'version' => $version,
                'input' => $input,
            ]);
        } catch (ConnectionException $exception) {
            throw ReplicateHttpError::fromTransport($exception, 'image prediction');
        }

        if (! $response->successful()) {
            throw ReplicateHttpError::from($response, 'image prediction');
        }

        $payload = $response->json();

        return is_array($payload) ? $payload : [];
    }

    /**
     * Polls until the prediction is terminal or the ceiling expires.
     *
     * @param  array<string, mixed>  $prediction
     * @return array<string, mixed>
     */
    private function resolveTerminal(array $prediction): array
    {
        $interval = max(1, (int) config('ai.replicate.image.poll_interval_seconds', 2));
        $deadline = now()->addSeconds(max(10, (int) config('ai.replicate.image.poll_timeout_seconds', 120)));

        while (now()->lessThan($deadline)) {
            $state = $prediction['status'] ?? null;

            if ($state === 'succeeded') {
                return $prediction;
            }

            if (in_array($state, ['failed', 'canceled'], true)) {
                $detail = is_string($prediction['error'] ?? null) && $prediction['error'] !== ''
                    ? $prediction['error']
                    : 'no failure details provided';

                throw new ProviderRequestException(SecretRedactor::message(
                    sprintf('The Replicate image prediction failed (%s).', $detail),
                ));
            }

            Sleep::for($interval)->seconds();

            $response = $this->get('predictions/'.(string) ($prediction['id'] ?? ''), 'image status poll');

            $payload = $response->json();

            if (is_array($payload)) {
                $prediction = $payload;
            }
        }

        throw new ProviderRequestException(
            'The Replicate image prediction did not finish in time. Retry the image generation in a moment.',
        );
    }

    private function get(string $path, string $context): Response
    {
        $pending = $this->pendingRequest();

        try {
            $response = $pending->get($path);
        } catch (ConnectionException $exception) {
            throw ReplicateHttpError::fromTransport($exception, $context);
        }

        if (! $response->successful()) {
            throw ReplicateHttpError::from($response, $context);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resultFrom(
        string $url,
        string $prompt,
        string $kind,
        string $model,
        string $aspectRatio,
        string $format,
        array $input,
    ): ImageResult {
        try {
            // Output files are served from Replicate's delivery CDN without
            // auth — the API token is deliberately NOT sent there.
            $response = $this->client
                ->build('replicate', null, $this->timeoutSeconds())
                ->get($url);
        } catch (ConnectionException $exception) {
            throw ReplicateHttpError::fromTransport($exception, 'image download');
        }

        if (! $response->successful()) {
            throw ReplicateHttpError::from($response, 'image download');
        }

        $bytes = $response->body();

        if (! is_string($bytes) || $bytes === '') {
            throw new ProviderRequestException(
                'The Replicate image response contained no image bytes.',
            );
        }

        $info = getimagesizefromstring($bytes);

        if ($info === false) {
            throw new ProviderRequestException(
                'The Replicate image response was not a decodable image.',
            );
        }

        $fingerprint = RequestFingerprint::generate('replicate', $model, [
            'kind' => $kind,
            'prompt' => $prompt,
        ]);

        $extension = strtolower(trim($format));
        $disk = (string) config('ai.artifact_disk');
        $path = sprintf('replicate/image/%s/%s.%s', $kind, $fingerprint, $extension === '' ? 'png' : $extension);

        Storage::disk($disk)->put($path, $bytes);

        return new ImageResult(
            disk: $disk,
            path: $path,
            mime: (string) ($info['mime'] ?? 'image/png'),
            sizeBytes: strlen($bytes),
            width: (int) $info[0],
            height: (int) $info[1],
            // The prediction carries no usage payload for this model; usage
            // and cost_actual stay null (never invented). The ledger records
            // the verified per-image pre-call estimate.
            usage: null,
            costActual: null,
            meta: [
                'provider' => 'replicate',
                'kind' => $kind,
                'model' => $model,
                'aspect_ratio' => $aspectRatio,
                'output_format' => $format,
            ],
        );
    }

    private function aspectRatio(string $kind): string
    {
        $configured = $this->resolved?->settings?->config['aspect_ratio'] ?? null;

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $default = (string) config(
            $kind === 'character_reference'
                ? 'ai.replicate.image.aspect_character'
                : 'ai.replicate.image.aspect_scene',
            $kind === 'character_reference' ? '1:1' : '9:16',
        );

        return trim($default) !== '' ? trim($default) : '1:1';
    }

    private function outputFormat(): string
    {
        $configured = $this->resolved?->settings?->config['output_format'] ?? null;

        if (is_string($configured) && trim($configured) !== '') {
            return strtolower(trim($configured));
        }

        $default = config('ai.replicate.image.output_format');

        return is_string($default) && trim($default) !== '' ? strtolower(trim($default)) : 'png';
    }

    private function credential(): string
    {
        $credential = $this->resolved?->credential;

        if (! is_string($credential) || $credential === '') {
            throw new ProviderConfigurationException(
                'No API credential is available for the Replicate image provider. Set IMAGE_API_KEY in your .env, or save the API key on the provider setting in Settings → AI Providers.',
            );
        }

        return $credential;
    }

    private function model(): string
    {
        $model = $this->resolved?->model;

        if (is_string($model) && trim($model) !== '') {
            return trim($model);
        }

        $default = config('ai.replicate.image.default_model');

        if (is_string($default) && trim($default) !== '') {
            return trim($default);
        }

        throw new ProviderConfigurationException(
            'No model is configured for the Replicate image provider. Set IMAGE_MODEL in your .env (verified budget tier: black-forest-labs/flux-schnell), or set "model" on the provider setting in Settings → AI Providers.',
        );
    }

    private function baseUrl(): ?string
    {
        $configured = $this->resolved?->settings?->config['base_url'] ?? null;

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $default = config('ai.replicate.base_url');

        return is_string($default) && $default !== '' ? $default : null;
    }

    private function timeoutSeconds(): ?int
    {
        $configured = $this->resolved?->settings?->config['timeout_seconds'] ?? null;

        if (is_int($configured) && $configured > 0) {
            return $configured;
        }

        $default = config('ai.timeouts.image');

        return is_int($default) && $default > 0 ? $default : 300;
    }

    private function pendingRequest(): PendingRequest
    {
        return $this->client
            ->build('replicate', $this->baseUrl(), $this->timeoutSeconds())
            ->withToken($this->credential())
            ->acceptJson();
    }
}
