<?php

namespace Tests\Feature\Phase8;

use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Jobs\GenerateCharacterReferenceJob;
use App\Jobs\GenerateFullVideoJob;
use App\Jobs\GenerateSceneImageJob;
use App\Jobs\GenerateSceneVideoJob;
use App\Jobs\GenerateStoryJob;
use App\Jobs\GenerateVoiceJob;
use App\Jobs\PlanScenesJob;
use App\Jobs\RenderVideoJob;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Queue-level failure hook: a job failed by the QUEUE itself (a worker
 * restart re-picking a job past the driver's retry_after →
 * MaxAttemptsExceededException, a timeout kill, or a driver fail()) never
 * reaches handle()'s try/catch, so its generation_jobs row would stay
 * queued/running forever — the UI would show "running" and every relaunch
 * would be blocked. Laravel calls failed() on the job instance in that
 * path; every wired job must settle its ledger row.
 */
class QueueFailureHooksTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_queue_level_failure_marks_the_pipeline_row_failed(): void
    {
        $row = $this->runningPipelineRow();

        (new GenerateFullVideoJob($row->project_id, $row->id, (int) $row->video_id, 'animated'))
            ->failed(new RuntimeException('GenerateFullVideoJob has been attempted too many times.'));

        $row->refresh();

        $this->assertSame(GenerationJobStatus::Failed, $row->status);
        $this->assertStringContainsString('attempted too many times', (string) $row->error_message);
        $this->assertSame(RuntimeException::class, $row->error_class);
        $this->assertNotNull($row->finished_at);
    }

    public function test_the_failure_hook_falls_back_to_an_actionable_message_without_exception(): void
    {
        $row = $this->runningPipelineRow();

        (new GenerateFullVideoJob($row->project_id, $row->id, (int) $row->video_id, 'animated'))->failed(null);

        $row->refresh();

        $this->assertSame(GenerationJobStatus::Failed, $row->status);
        $this->assertStringContainsString('interrupted', (string) $row->error_message);
    }

    public function test_the_failure_hook_never_overwrites_a_row_already_failed_by_handle(): void
    {
        $row = $this->runningPipelineRow();

        $row->update([
            'status' => GenerationJobStatus::Failed,
            'finished_at' => now(),
            'error_message' => 'AI animation failed after 1 attempt(s) and the pipeline will not assemble an incomplete video.',
            'error_class' => GenerateFullVideoJob::class,
        ]);

        (new GenerateFullVideoJob($row->project_id, $row->id, (int) $row->video_id, 'animated'))
            ->failed(new RuntimeException('GenerateFullVideoJob has been attempted too many times.'));

        $row->refresh();

        $this->assertStringContainsString('will not assemble an incomplete video', (string) $row->error_message);
    }

    public function test_the_failure_hook_ignores_rows_that_already_finished(): void
    {
        $row = $this->runningPipelineRow();

        $row->update(['status' => GenerationJobStatus::Succeeded, 'progress' => 100, 'finished_at' => now()]);

        (new GenerateFullVideoJob($row->project_id, $row->id, (int) $row->video_id, 'animated'))
            ->failed(new RuntimeException('GenerateFullVideoJob has been attempted too many times.'));

        $this->assertSame(GenerationJobStatus::Succeeded, $row->refresh()->status);
    }

    public function test_every_wired_generation_job_settles_its_row_when_the_queue_fails_it(): void
    {
        $constructors = [
            'story_generation' => fn (int $rowId) => new GenerateStoryJob(1, $rowId, 'idea', 1),
            'scene_planning' => fn (int $rowId) => new PlanScenesJob(1, $rowId, 1),
            'character_reference' => fn (int $rowId) => new GenerateCharacterReferenceJob(1, $rowId, 1),
            'scene_image' => fn (int $rowId) => new GenerateSceneImageJob(1, $rowId, 1),
            'scene_video' => fn (int $rowId) => new GenerateSceneVideoJob(1, $rowId, 1),
            'voice_generation' => fn (int $rowId) => new GenerateVoiceJob(1, $rowId, 'narration:1', 1, null, false),
            'video_render' => fn (int $rowId) => new RenderVideoJob(1, $rowId, 1),
            'full_video_pipeline' => fn (int $rowId) => new GenerateFullVideoJob(1, $rowId, 1, 'animated'),
        ];

        foreach ($constructors as $type => $constructor) {
            $row = GenerationJob::factory()->create([
                'type' => $type,
                'status' => GenerationJobStatus::Running,
                'attempts' => 1,
                'max_attempts' => 1,
            ]);

            $constructor($row->id)->failed(new RuntimeException('queue worker was interrupted'));

            $row->refresh();

            $this->assertSame(
                GenerationJobStatus::Failed,
                $row->status,
                "the {$type} job must settle its ledger row on a queue-level failure",
            );
            $this->assertNotNull($row->finished_at, "the {$type} job must stamp finished_at on failure");
        }
    }

    private function runningPipelineRow(): GenerationJob
    {
        $video = Video::factory()->forProject(Project::factory()->create())->create();

        return $video->generationJobs()->create([
            'type' => GenerationJobType::FullVideoPipeline,
            'status' => GenerationJobStatus::Running,
            'attempts' => 1,
            'max_attempts' => 1,
            'progress' => 35,
            'payload' => ['mode' => 'animated', 'stage' => 'animating'],
            'video_id' => $video->id,
        ]);
    }
}
