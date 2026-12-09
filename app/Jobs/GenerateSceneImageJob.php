<?php

namespace App\Jobs;

use App\AI\Exceptions\ProviderException;
use App\AI\Inputs\CharacterBrief;
use App\AI\Inputs\SceneBrief;
use App\AI\ProviderCallContext;
use App\AI\ProviderManager;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Enums\ProviderCapability;
use App\Enums\ProviderOperation;
use App\Enums\SceneStatus;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Video;
use App\Services\ImageAssetPersister;
use App\Services\SafetyPromptRecovery;
use App\Services\SafetyRecoveryOutcome;
use App\Services\SceneImageDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Generates one scene image via the configured image provider (using the
 * characters' reference images where available) and persists it as the
 * scene's image asset. Queue job never retries ($tries = 1); provider-level
 * retries live in the gateway, and safety rejections recover through
 * SafetyPromptRecovery (automatic prompt rewrite + bounded retry). Failures
 * mark ONLY their own scene.
 */
final class GenerateSceneImageJob implements ShouldQueue
{
    use Dispatchable, FailsGenerationJob, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 420;

    public function __construct(
        public readonly int $projectId,
        public readonly int $generationJobId,
        public readonly int $sceneId,
        public readonly bool $force = false,
        public readonly ?string $promptOverride = null,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("scene-image:{$this->sceneId}"))->expireAfter(420),
        ];
    }

    public function handle(
        ProviderManager $manager,
        SafetyPromptRecovery $recovery,
        ImageAssetPersister $persister,
        SceneImageDispatcher $sceneDispatcher,
    ): void {
        $job = GenerationJob::query()->find($this->generationJobId);
        $project = Project::query()->find($this->projectId);
        $scene = Scene::query()->find($this->sceneId);
        $video = $scene?->video;

        if ($job === null || $project === null || $scene === null || $video === null
            || $job->type !== GenerationJobType::SceneImage
            || ($job->video_id !== null && $job->video_id !== $video->id)) {
            return;
        }

        if ($job->status !== GenerationJobStatus::Queued) {
            return;
        }

        // Job-level dedupe: a scene that already has a ready image is never
        // regenerated without an explicit regenerate flag.
        if (! $this->force && $scene->status === SceneStatus::Ready && $scene->image_asset_id !== null) {
            $job->update([
                'status' => GenerationJobStatus::Succeeded,
                'progress' => 100,
                'started_at' => now(),
                'finished_at' => now(),
                'result' => [
                    'scene_id' => $scene->id,
                    'asset_id' => $scene->image_asset_id,
                    'skipped' => true,
                ],
                'error_message' => null,
                'error_class' => null,
            ]);

            return;
        }

        $this->run($manager, $recovery, $persister, $sceneDispatcher, $job, $project, $video, $scene);
    }

    private function run(
        ProviderManager $manager,
        SafetyPromptRecovery $recovery,
        ImageAssetPersister $persister,
        SceneImageDispatcher $sceneDispatcher,
        GenerationJob $job,
        Project $project,
        Video $video,
        Scene $scene,
    ): void {
        // The dispatcher owns required-character matching (full names AND
        // short forms like "Hagrid") so a queued scene and its job always
        // agree on which reference images must be attached.
        $required = $sceneDispatcher->requiredCharacters($project, $scene);

        $missing = $required->filter(fn ($character): bool => $character->reference_asset_id === null);

        if ($missing->isNotEmpty()) {
            // Prerequisite failure: retryable after the references exist, so
            // the scene stays image_pending (it is not marked failed).
            $job->update([
                'status' => GenerationJobStatus::Failed,
                'attempts' => $job->attempts + 1,
                'started_at' => now(),
                'finished_at' => now(),
                'error_class' => self::class,
                'error_message' => sprintf(
                    'Scene %d needs character reference images first: %s. Generate the character references, then retry this scene.',
                    $scene->number,
                    $missing->pluck('name')->implode(', '),
                ),
            ]);

            return;
        }

        $scene->update(['status' => SceneStatus::ImageGenerating, 'error_message' => null]);

        $job->update([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
            'progress' => 10,
        ]);

        try {
            $resolved = $manager->resolve(ProviderCapability::Image, $project);

            $briefs = $required
                ->map(fn ($character): CharacterBrief => new CharacterBrief(
                    name: $character->name,
                    description: $character->description,
                    consistencyNotes: $character->consistency_notes,
                    referenceDisk: $character->referenceAsset?->disk,
                    referencePath: $character->referenceAsset?->path,
                ))
                ->all();

            $sceneBrief = new SceneBrief(
                number: $scene->number,
                imagePrompt: $scene->image_prompt,
                backgroundDescription: $scene->background_description,
                durationSeconds: (float) $scene->duration_seconds,
                characterNames: $required->pluck('name')->all(),
                style: $video->effectiveVisualStyle(),
            );

            $outcome = $recovery->sceneImage(
                $project,
                $job,
                $resolved,
                new ProviderCallContext($project->id, $job->id, $project->user_id, ProviderOperation::SceneImage, $video->id),
                $sceneBrief,
                $briefs,
                $this->promptOverride,
            );

            if (! $outcome->succeeded) {
                // Safety recovery exhausted (or the rewrite failed): the
                // failure is fully recorded (history + actionable message)
                // and NOT rethrown — it is a recorded outcome, not a crash.
                $this->failRecovered($job, $outcome, $scene);

                return;
            }

            $asset = $persister->persistSceneImage(
                $scene,
                $outcome->result,
                $job,
                $resolved->provider,
                $resolved->model,
                $outcome->adjusted() ? $outcome->meta() : null,
            );

            $result = [
                'scene_id' => $scene->id,
                'scene_number' => $scene->number,
                'asset_id' => $asset->id,
            ];

            if ($outcome->adjusted()) {
                $result['safety_recovery'] = $outcome->meta();
            }

            $job->update([
                'status' => GenerationJobStatus::Succeeded,
                'progress' => 100,
                'finished_at' => now(),
                'result' => $result,
                'error_message' => null,
                'error_class' => null,
            ]);
        } catch (Throwable $exception) {
            $this->failJob($job, $exception, $scene);

            throw $exception;
        }
    }

    private function failRecovered(GenerationJob $job, SafetyRecoveryOutcome $outcome, ?Scene $scene): void
    {
        $last = $outcome->history === [] ? null : $outcome->history[array_key_last($outcome->history)];

        $message = ($last !== null && ($last['type'] ?? null) === 'rewrite_failed')
            ? sprintf(
                'The image prompt was rejected by the safety system and the automatic prompt adjustment failed: %s',
                (string) $outcome->error?->getMessage(),
            )
            : sprintf(
                'The image prompt was rejected by the provider\'s safety system after %d automatic prompt adjustment(s). Edit the image prompt and try again.',
                $outcome->rewrites,
            );

        DB::transaction(function () use ($job, $outcome, $message, $scene): void {
            $job->update([
                'status' => GenerationJobStatus::Failed,
                'finished_at' => now(),
                'error_class' => mb_substr($outcome->error !== null ? $outcome->error::class : self::class, 0, 120),
                'error_message' => mb_substr($message, 0, 2000),
                'result' => ['safety_recovery' => $outcome->meta()],
                'attempts' => max($job->attempts, DB::table('provider_calls')->where('generation_job_id', $job->id)->count()),
            ]);

            if ($scene !== null) {
                $scene->update([
                    'status' => SceneStatus::Failed,
                    'error_message' => mb_substr($message, 0, 2000),
                ]);
            }
        });
    }

    private function failJob(GenerationJob $job, Throwable $exception, ?Scene $scene): void
    {
        $message = $exception instanceof ProviderException
            ? $exception->getMessage()
            : 'Scene image generation failed unexpectedly. Check the application logs and try again.';

        DB::transaction(function () use ($job, $exception, $message, $scene): void {
            $job->update([
                'status' => GenerationJobStatus::Failed,
                'finished_at' => now(),
                'error_class' => mb_substr($exception::class, 0, 120),
                'error_message' => mb_substr($message, 0, 2000),
                'attempts' => max($job->attempts, DB::table('provider_calls')->where('generation_job_id', $job->id)->count()),
            ]);

            // The scene is reset to failed for ANY failure class: a scene
            // stuck in image_generating is never recoverable from the UI and
            // would block the render pre-flight forever.
            if ($scene !== null) {
                $scene->update([
                    'status' => SceneStatus::Failed,
                    'error_message' => mb_substr($message, 0, 2000),
                ]);
            }
        });
    }
}
