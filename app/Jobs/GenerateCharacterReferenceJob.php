<?php

namespace App\Jobs;

use App\AI\Exceptions\ProviderException;
use App\AI\Inputs\CharacterBrief;
use App\AI\ProviderCallContext;
use App\AI\ProviderManager;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Enums\ProviderCapability;
use App\Enums\ProviderOperation;
use App\Models\GenerationJob;
use App\Models\Project;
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
 * Generates one character reference image via the configured image provider
 * and persists it as the character's reference asset. Queue job never retries
 * ($tries = 1); provider-level retries live in the gateway, and safety
 * rejections recover through SafetyPromptRecovery (automatic prompt rewrite +
 * bounded retry). On success, when every project character has a reference
 * image, pending scene-image jobs are dispatched (references are generated
 * BEFORE dependent scene batches).
 */
final class GenerateCharacterReferenceJob implements ShouldQueue
{
    use Dispatchable, FailsGenerationJob, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 420;

    public function __construct(
        public readonly int $projectId,
        public readonly int $generationJobId,
        public readonly int $characterId,
        public readonly ?string $promptOverride = null,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("character-reference:{$this->characterId}"))->expireAfter(420),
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
        $character = $project?->characters()->find($this->characterId);

        if ($job === null || $project === null || $character === null || $job->type !== GenerationJobType::CharacterReference) {
            return;
        }

        if ($job->status !== GenerationJobStatus::Queued) {
            return;
        }

        // Duplicate dispatch: the character already has a reference image, so
        // succeed without a provider call (no duplicate spend).
        if ($character->reference_asset_id !== null) {
            $job->update([
                'status' => GenerationJobStatus::Succeeded,
                'progress' => 100,
                'started_at' => now(),
                'finished_at' => now(),
                'result' => [
                    'character_id' => $character->id,
                    'asset_id' => $character->reference_asset_id,
                    'skipped' => true,
                ],
                'error_message' => null,
                'error_class' => null,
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
            $resolved = $manager->resolve(ProviderCapability::Image, $project);

            $brief = new CharacterBrief(
                name: $character->name,
                description: $character->description,
                consistencyNotes: $character->consistency_notes,
            );

            $outcome = $recovery->characterReference(
                $project,
                $job,
                $resolved,
                new ProviderCallContext($project->id, $job->id, $project->user_id, ProviderOperation::CharacterReference),
                $brief,
                $project->visual_style,
                $this->promptOverride,
            );

            if (! $outcome->succeeded) {
                // Safety recovery exhausted (or the rewrite failed): the
                // failure is fully recorded (history + actionable message)
                // and NOT rethrown — it is a recorded outcome, not a crash.
                $this->failRecovered($job, $outcome);

                return;
            }

            $asset = $persister->persistCharacterReference(
                $character,
                $outcome->result,
                $job,
                $resolved->provider,
                $resolved->model,
                $outcome->adjusted() ? $outcome->meta() : null,
            );

            $result = [
                'character_id' => $character->id,
                'character_name' => $character->name,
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

            // Dependency fan-out: once every character has a reference image,
            // the waiting scene images of every video in the project may be
            // queued (references are project-level and shared by all videos).
            if ($project->characters()->whereNull('reference_asset_id')->doesntExist()) {
                foreach ($project->videos()->get() as $video) {
                    $sceneDispatcher->dispatchPendingForVideo($video);
                }
            }
        } catch (Throwable $exception) {
            $this->failJob($job, $exception);

            throw $exception;
        }
    }

    private function failRecovered(GenerationJob $job, SafetyRecoveryOutcome $outcome): void
    {
        $last = $outcome->history === [] ? null : $outcome->history[array_key_last($outcome->history)];

        $message = ($last !== null && ($last['type'] ?? null) === 'rewrite_failed')
            ? sprintf(
                'The character description was rejected by the safety system and the automatic prompt adjustment failed: %s',
                (string) $outcome->error?->getMessage(),
            )
            : sprintf(
                'The character reference prompt was rejected by the provider\'s safety system after %d automatic prompt adjustment(s). Edit the character description and try again.',
                $outcome->rewrites,
            );

        DB::transaction(function () use ($job, $outcome, $message): void {
            $job->update([
                'status' => GenerationJobStatus::Failed,
                'finished_at' => now(),
                'error_class' => mb_substr($outcome->error !== null ? $outcome->error::class : self::class, 0, 120),
                'error_message' => mb_substr($message, 0, 2000),
                'result' => ['safety_recovery' => $outcome->meta()],
                'attempts' => max($job->attempts, DB::table('provider_calls')->where('generation_job_id', $job->id)->count()),
            ]);
        });
    }

    private function failJob(GenerationJob $job, Throwable $exception): void
    {
        $message = $exception instanceof ProviderException
            ? $exception->getMessage()
            : 'Character reference generation failed unexpectedly. Check the application logs and try again.';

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
