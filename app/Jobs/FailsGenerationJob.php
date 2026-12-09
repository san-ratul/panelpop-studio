<?php

namespace App\Jobs;

use App\Enums\GenerationJobStatus;
use App\Models\GenerationJob;
use Throwable;

/**
 * Queue-level failure hook for generation jobs.
 *
 * A queue job can fail OUTSIDE handle()'s try/catch — most commonly when a
 * worker restart re-picks a job that sat invisible past the driver's
 * retry_after (MaxAttemptsExceededException), or when a timeout kill or
 * driver fail() path fires. Laravel then calls failed() on the job
 * instance; without it the generation_jobs ledger row stays queued/running
 * forever, which keeps the UI showing "running", blocks relaunches, and
 * wedges the pipeline's WithoutOverlapping guard.
 *
 * Only non-terminal rows are settled: a failure message already persisted
 * by handle() (abort()/failJob()) is never overwritten with a generic one.
 */
trait FailsGenerationJob
{
    public function failed(?Throwable $exception): void
    {
        $job = GenerationJob::query()->find($this->generationJobId);

        if ($job === null || ! in_array($job->status, [GenerationJobStatus::Queued, GenerationJobStatus::Running], true)) {
            return;
        }

        $job->update([
            'status' => GenerationJobStatus::Failed,
            'finished_at' => now(),
            'error_message' => mb_substr(
                $exception?->getMessage()
                    ?? 'The queue job was interrupted before it finished (worker restart, timeout, or queue failure). Launch the generation again — completed work is not repeated.',
                0,
                2000,
            ),
            'error_class' => mb_substr($exception !== null ? $exception::class : static::class, 0, 120),
        ]);
    }
}
