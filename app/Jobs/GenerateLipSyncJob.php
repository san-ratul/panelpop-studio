<?php

namespace App\Jobs;

use App\AI\LipSync\LipSyncManager;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Video;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Dialogue-driven lip sync for ONE scene (MuseTalk adapter, GPU-locked):
 * animates the scene's video clip against its dialogue/narration audio and
 * stores a NEW artifact — the original generated clip is never modified.
 * Failures mark only their own scene's lipsync_status = failed.
 */
final class GenerateLipSyncJob implements ShouldQueue
{
    use Dispatchable, FailsGenerationJob, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly int $projectId,
        public readonly int $generationJobId,
        public readonly int $sceneId,
        public readonly ?int $videoId,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("lipsync:{$this->sceneId}"))->expireAfter($this->timeout + 120),
        ];
    }

    public function handle(LipSyncManager $manager): void
    {
        $job = GenerationJob::query()->find($this->generationJobId);
        $project = Project::query()->find($this->projectId);
        $scene = Scene::query()->find($this->sceneId);
        $video = $scene?->video;

        if ($job === null || $project === null || $scene === null || $video === null
            || $job->type !== GenerationJobType::LipSync
            || ($this->videoId !== null && $this->videoId !== $video->id)) {
            return;
        }

        if ($job->status !== GenerationJobStatus::Queued) {
            return;
        }

        $job->update([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
            'progress' => 10,
        ]);

        $scene->update(['lipsync_status' => 'processing']);

        try {
            $asset = $manager->processScene($scene);

            $job->update([
                'status' => GenerationJobStatus::Succeeded,
                'progress' => 100,
                'finished_at' => now(),
                'result' => [
                    'scene_id' => $scene->id,
                    'scene_number' => $scene->number,
                    'asset_id' => $asset->id,
                ],
                'error_message' => null,
                'error_class' => null,
            ]);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($job, $exception, $scene): void {
                $job->update([
                    'status' => GenerationJobStatus::Failed,
                    'finished_at' => now(),
                    'error_class' => mb_substr($exception::class, 0, 120),
                    'error_message' => mb_substr($exception->getMessage(), 0, 2000),
                ]);

                $scene->update([
                    'lipsync_status' => 'failed',
                    'lipsync_meta' => array_merge((array) ($scene->lipsync_meta ?? []), [
                        'error' => mb_substr($exception->getMessage(), 0, 300),
                    ]),
                ]);
            });

            throw $exception;
        }
    }
}
