<?php

namespace App\Console\Commands;

use App\Enums\AssetType;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Enums\ProjectStatus;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Services\GenerationJobGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Stale-generation sweep (PHASE_06: scheduler entry). A worker crash (or a
 * restart that re-picks a job after the driver's retry_after and fails it
 * before handle() runs) can leave a queued/running generation job row of
 * ANY type forever — which keeps the UI showing "running", blocks future
 * launches for the video/project, or leaves a project stuck in `rendering`.
 * Also removes orphaned render temp dirs and quarantined gate artifacts
 * older than the configured retention.
 */
class SweepStaleRenders extends Command
{
    protected $signature = 'render:sweep-stale';

    protected $description = 'Cancel stale generation job rows (any type), resolve stuck rendering projects, and remove orphaned render temp/quarantine files';

    private const ORPHAN_HOURS = 24;

    public function handle(): int
    {
        // Generic pass over every job type (story, planning, images, videos,
        // voices, references, pipeline, render): any queued/running row not
        // touched for the stale window is dead — live jobs update their row
        // continuously (the pipeline polls every few seconds, provider jobs
        // finish well inside the window).
        $cancelled = GenerationJob::query()
            ->whereIn('status', [GenerationJobStatus::Queued->value, GenerationJobStatus::Running->value])
            ->where('updated_at', '<', now()->subMinutes(GenerationJobGuard::STALE_MINUTES))
            ->update([
                'status' => GenerationJobStatus::Cancelled->value,
                'finished_at' => now(),
                'error_message' => 'This job was cancelled automatically because it appeared stuck (no update for '.GenerationJobGuard::STALE_MINUTES.' minutes).',
                'error_class' => GenerationJobGuard::class,
            ]);

        $resolved = 0;

        Project::query()
            ->where('status', ProjectStatus::Rendering->value)
            ->each(function (Project $project) use (&$resolved): void {
                $hasActiveJob = $project->generationJobs()
                    ->where('type', GenerationJobType::VideoRender->value)
                    ->whereIn('status', [GenerationJobStatus::Queued->value, GenerationJobStatus::Running->value])
                    ->where('updated_at', '>=', now()->subMinutes(GenerationJobGuard::STALE_MINUTES))
                    ->exists();

                if ($hasActiveJob) {
                    return;
                }

                $hasCompletedVideo = $project->assets()
                    ->where('type', AssetType::Video->value)
                    ->exists();

                $project->update([
                    'status' => $hasCompletedVideo ? ProjectStatus::Completed : ProjectStatus::Failed,
                ]);

                $resolved++;
            });

        $tempCleaned = $this->cleanTempDirs();
        $quarantineCleaned = $this->cleanQuarantine();

        $this->info(sprintf(
            'Render sweep: %d stale job(s) cancelled, %d stuck project(s) resolved, %d temp dir(s) and %d quarantined artifact(s) removed.',
            $cancelled,
            $resolved,
            $tempCleaned,
            $quarantineCleaned,
        ));

        return self::SUCCESS;
    }

    private function cleanTempDirs(): int
    {
        $root = (string) config('ffmpeg.temp_dir', storage_path('app/rendering'));
        $cutoff = now()->subHours((int) config('ffmpeg.temp_max_age_hours', self::ORPHAN_HOURS))->getTimestamp();

        if (! is_dir($root)) {
            return 0;
        }

        $removed = 0;

        foreach (glob($root.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) !== false && filemtime($dir) < $cutoff) {
                $this->deleteDirectory($dir);
                $removed++;
            }
        }

        return $removed;
    }

    private function cleanQuarantine(): int
    {
        $disk = Storage::disk((string) config('ai.artifact_disk'));
        $cutoff = now()->subHours(self::ORPHAN_HOURS);

        $removed = 0;

        foreach ($disk->directories('renders') ?: [] as $projectDir) {
            $quarantine = $projectDir.'/quarantine';

            foreach ($disk->files($quarantine) ?: [] as $file) {
                $lastModified = $disk->lastModified($file);

                if ($lastModified < $cutoff->getTimestamp()) {
                    $disk->delete($file);
                    $removed++;
                }
            }
        }

        return $removed;
    }

    private function deleteDirectory(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }
}
