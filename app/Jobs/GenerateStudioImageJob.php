<?php

namespace App\Jobs;

use App\AI\Contracts\GenerativeImageProvider;
use App\AI\Exceptions\ProviderConfigurationException;
use App\AI\Exceptions\ProviderException;
use App\AI\Inputs\ImageGenerationInput;
use App\AI\ProviderCallContext;
use App\AI\ProviderGateway;
use App\AI\ProviderManager;
use App\AI\Results\ImageResult;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Enums\ProviderCapability;
use App\Enums\ProviderOperation;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Services\Cost\PricingEngine;
use App\Services\StudioImagePersister;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Freeform Image-Generation-Studio generation: one queued job produces one
 * (or a small batch of) studio image(s) with the user's own prompt — the
 * prompt is sent verbatim, never silently rewritten. Results are NEW
 * gallery assets (never overwriting scene/character assets) and keep the
 * full generation metadata (provider, model, prompt, negative prompt,
 * settings, seed) in the asset meta for the studio's history panel.
 */
final class GenerateStudioImageJob implements ShouldQueue
{
    use Dispatchable, FailsGenerationJob, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly int $projectId,
        public readonly int $generationJobId,
        public readonly array $payload,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('image-studio:'.$this->projectId))->expireAfter($this->timeout + 120),
        ];
    }

    public function handle(ProviderManager $manager, ProviderGateway $gateway, StudioImagePersister $persister, PricingEngine $pricing): void
    {
        $job = GenerationJob::query()->find($this->generationJobId);
        $project = Project::query()->find($this->projectId);

        if ($job === null || $project === null || $job->type !== GenerationJobType::ImageStudio) {
            return;
        }

        if ($job->status !== GenerationJobStatus::Queued) {
            return;
        }

        $input = $this->buildInput();

        if ($input === null) {
            $job->update([
                'status' => GenerationJobStatus::Failed,
                'started_at' => now(),
                'finished_at' => now(),
                'error_class' => self::class,
                'error_message' => 'The stored studio generation request is incomplete. Launch the generation again from the Image Studio.',
            ]);

            return;
        }

        $job->update([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
            'progress' => 10,
        ]);

        try {
            $requestedProvider = $this->payload['provider'] ?? null;
            $resolved = is_string($requestedProvider) && trim($requestedProvider) !== ''
                ? $manager->resolveExplicit(trim($requestedProvider), ProviderCapability::Image, $project)
                : $manager->resolve(ProviderCapability::Image, $project);

            $adapter = $resolved->adapter;

            if (! $adapter instanceof GenerativeImageProvider) {
                throw new ProviderConfigurationException(sprintf(
                    'The configured %s image provider does not support freeform Image Studio generation (it only serves the storyboard pipeline). Pick a provider with freeform support.',
                    $resolved->provider,
                ));
            }

            $estimateInput = [
                'kind' => 'studio',
                'prompt_chars' => mb_strlen($input->prompt),
            ];

            $result = $gateway->call(
                $resolved,
                $estimateInput,
                fn (): ImageResult => $adapter->generateImage($input),
                new ProviderCallContext($project->id, $job->id, $project->user_id, ProviderOperation::StudioImage),
            );

            $asset = $persister->persistStudioImage($project, $result, $job, $resolved->provider, $resolved->model, [
                'prompt' => $input->prompt,
                'negative_prompt' => $input->negativePrompt,
                'width' => $input->width,
                'height' => $input->height,
                'steps' => $input->steps,
                'guidance' => $input->guidance,
                'seed' => $input->seed,
                'num_images' => $input->numImages,
            ]);

            $localCost = $pricing->estimateCredits($resolved->provider, (string) $resolved->model, 1);

            $job->update([
                'status' => GenerationJobStatus::Succeeded,
                'progress' => 100,
                'finished_at' => now(),
                'result' => [
                    'asset_id' => $asset->id,
                    'provider' => $resolved->provider,
                    'model' => $resolved->model,
                    'local_generation' => $localCost->pricingUnit === 'local_gpu',
                    'estimated_credits' => $localCost->credits,
                ],
                'error_message' => null,
                'error_class' => null,
            ]);
        } catch (Throwable $exception) {
            $this->failJob($job, $exception);

            throw $exception;
        }
    }

    private function buildInput(): ?ImageGenerationInput
    {
        $prompt = $this->payload['prompt'] ?? null;

        if (! is_string($prompt) || trim($prompt) === '') {
            return null;
        }

        $int = fn ($key, $default): int => is_numeric($this->payload[$key] ?? null) ? (int) $this->payload[$key] : $default;

        $seed = $this->payload['seed'] ?? null;
        $seed = is_numeric($seed) ? (int) $seed : null;

        return new ImageGenerationInput(
            prompt: trim($prompt),
            negativePrompt: is_string($this->payload['negative_prompt'] ?? null) && trim($this->payload['negative_prompt']) !== ''
                ? trim($this->payload['negative_prompt'])
                : null,
            width: max(1, $int('width', 1024)),
            height: max(1, $int('height', 1024)),
            steps: max(1, $int('steps', 30)),
            guidance: is_numeric($this->payload['guidance'] ?? null) ? (float) $this->payload['guidance'] : 3.0,
            seed: $seed,
            numImages: max(1, $int('num_images', 1)),
        );
    }

    private function failJob(GenerationJob $job, Throwable $exception): void
    {
        $message = $exception instanceof ProviderException
            ? $exception->getMessage()
            : 'Image Studio generation failed unexpectedly. Check the application logs and try again.';

        DB::transaction(function () use ($job, $exception, $message): void {
            $job->update([
                'status' => GenerationJobStatus::Failed,
                'finished_at' => now(),
                'error_class' => mb_substr($exception::class, 0, 120),
                'error_message' => mb_substr($message, 0, 2000),
                'attempts' => max($job->attempts, DB::table('provider_calls')->where('generation_job_id', $job->id)->count()),
            ]);
        });
    }
}
