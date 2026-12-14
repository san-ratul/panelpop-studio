<?php

namespace App\Jobs;

use App\Enums\AssetStatus;
use App\Enums\AssetType;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Models\Asset;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Timeline;
use App\Models\Video;
use App\Services\Render\RenderSettings;
use App\Services\Render\TimelineExportValidator;
use App\Services\Render\TimelineVideoExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * FFmpeg export from the SAVED editing timeline (Video Editor): renders
 * exactly what the timeline says — clip order, trimming, transitions,
 * replaced/repositioned audio, per-clip volume/fades — validates the output
 * with ffprobe and publishes MP4 (+SRT sidecar when a subtitle track has
 * cues) as the video's final assets. Editing NEVER regenerates AI content:
 * this job reads existing media only.
 */
final class ExportTimelineJob implements ShouldQueue
{
    use Dispatchable, FailsGenerationJob, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(
        public readonly int $projectId,
        public readonly int $generationJobId,
        public readonly ?int $videoId,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(sprintf('timeline-export:%d', $this->videoId ?? $this->projectId)))->expireAfter($this->timeout + 120),
        ];
    }

    public function handle(
        TimelineVideoExporter $exporter,
        RenderSettings $settings,
        TimelineExportValidator $validator,
    ): void {
        $job = GenerationJob::query()->find($this->generationJobId);
        $project = Project::query()->find($this->projectId);
        $video = $this->videoId !== null ? Video::query()->find($this->videoId) : null;

        if ($job === null || $project === null || $video === null || $job->type !== GenerationJobType::TimelineExport) {
            return;
        }

        if ($job->status !== GenerationJobStatus::Queued) {
            return;
        }

        $timeline = Timeline::query()->where('video_id', $video->id)->first();

        if ($timeline === null) {
            $job->update([
                'status' => GenerationJobStatus::Failed,
                'started_at' => now(),
                'finished_at' => now(),
                'error_class' => self::class,
                'error_message' => 'No timeline exists for this video yet. Open the Video Editor first.',
            ]);

            return;
        }

        $job->update([
            'status' => GenerationJobStatus::Running,
            'attempts' => $job->attempts + 1,
            'started_at' => now(),
            'progress' => 5,
        ]);

        $workDir = $settings->tempDir.'/timeline-'.Str::ulid();

        try {
            if (! is_dir($workDir)) {
                mkdir($workDir, 0777, true);
            }

            $exported = $exporter->export(
                $timeline,
                $workDir,
                fn (string $stage, int $done, int $total): bool => $job->update([
                    'progress' => (int) min(90, 5 + ($done / max(1, $total)) * 85),
                    'payload' => array_merge((array) $job->payload, ['stage' => $stage]),
                ]),
            );

            // FFprobe validation BEFORE publishing: contract compliance.
            $absolute = $exported['mp4'];

            $hasAudio = $this->timelineHasAudioClips($timeline);
            $violations = $validator->violations($absolute, $hasAudio, $exported['duration']);

            if ($violations !== []) {
                throw new \RuntimeException('The exported video failed validation: '.implode('; ', array_slice($violations, 0, 3)));
            }

            $this->publish($video, $exported['mp4'], $exported['srt'], $exported['duration'], $timeline->version);

            $job->update([
                'status' => GenerationJobStatus::Succeeded,
                'progress' => 100,
                'finished_at' => now(),
                'result' => [
                    'duration_seconds' => $exported['duration'],
                    'timeline_version' => $timeline->version,
                    'validated' => true,
                ],
                'error_message' => null,
                'error_class' => null,
            ]);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($job, $exception): void {
                $job->update([
                    'status' => GenerationJobStatus::Failed,
                    'finished_at' => now(),
                    'error_class' => mb_substr($exception::class, 0, 120),
                    'error_message' => mb_substr($exception->getMessage(), 0, 2000),
                ]);
            });

            throw $exception;
        } finally {
            $this->cleanupWorkDir($workDir, $settings);
        }
    }

    private function timelineHasAudioClips(Timeline $timeline): bool
    {
        $data = $timeline->data ?? [];
        $tracks = is_array($data['tracks'] ?? null) ? $data['tracks'] : [];
        $clips = is_array($data['clips'] ?? null) ? $data['clips'] : [];

        $audioTrackIds = [];

        foreach ($tracks as $track) {
            if (is_array($track) && in_array($track['type'] ?? '', ['narration', 'dialogue', 'music', 'sfx'], true)) {
                $audioTrackIds[] = (string) $track['id'];
            }
        }

        foreach ($clips as $clip) {
            if (is_array($clip)
                && in_array((string) ($clip['trackId'] ?? ''), $audioTrackIds, true)
                && filter_var($clip['muted'] ?? false, FILTER_VALIDATE_BOOLEAN) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Publishes the export: replaces the video's previous Video/Subtitle
     * assets in one transaction (previous files deleted only after the new
     * rows are committed — the previous export survives a failure).
     */
    private function publish(Video $video, string $mp4Path, ?string $srtPath, float $duration, int $timelineVersion): void
    {
        $disk = (string) config('ai.artifact_disk');
        $storage = Storage::disk($disk);

        $videoDiskPath = sprintf('renders/%d/%s.mp4', $video->project_id, Str::ulid());
        $srtDiskPath = $srtPath !== null ? sprintf('renders/%d/%s.srt', $video->project_id, Str::ulid()) : null;

        $this->storeLocalFile($storage, $videoDiskPath, $mp4Path);

        if ($srtDiskPath !== null) {
            $this->storeLocalFile($storage, $srtDiskPath, $srtPath);
        }

        $previous = $video->assets()
            ->whereIn('type', [AssetType::Video->value, AssetType::Subtitle->value])
            ->get();

        $previousFiles = $previous->map(
            static fn (Asset $asset): array => ['disk' => $asset->disk, 'path' => $asset->path],
        )->all();

        DB::transaction(function () use ($video, $disk, $videoDiskPath, $srtDiskPath, $duration, $timelineVersion, $previous): void {
            Asset::query()->whereIn('id', $previous->pluck('id')->all())->delete();

            Asset::query()->create([
                'project_id' => $video->project_id,
                'video_id' => $video->id,
                'type' => AssetType::Video,
                'disk' => $disk,
                'path' => $videoDiskPath,
                'original_filename' => basename($videoDiskPath),
                'mime' => 'video/mp4',
                'size_bytes' => (int) (Storage::disk($disk)->size($videoDiskPath) ?: 0),
                'meta' => [
                    'source' => 'timeline_export',
                    'timeline_version' => $timelineVersion,
                    'duration_seconds' => $duration,
                    'rendered_at' => now()->toIso8601String(),
                ],
                'status' => AssetStatus::Ready,
            ]);

            if ($srtDiskPath !== null) {
                Asset::query()->create([
                    'project_id' => $video->project_id,
                    'video_id' => $video->id,
                    'type' => AssetType::Subtitle,
                    'disk' => $disk,
                    'path' => $srtDiskPath,
                    'original_filename' => basename($srtDiskPath),
                    'mime' => 'application/x-subrip',
                    'size_bytes' => (int) (Storage::disk($disk)->size($srtDiskPath) ?: 0),
                    'meta' => ['source' => 'timeline_export'],
                    'status' => AssetStatus::Ready,
                ]);
            }
        });

        foreach ($previousFiles as $file) {
            Storage::disk($file['disk'])->delete($file['path']);
        }
    }

    private function storeLocalFile($storage, string $diskPath, string $localPath): void
    {
        $stream = fopen($localPath, 'rb');

        if ($stream === false) {
            throw new \RuntimeException('The exported artifact could not be read: '.$localPath);
        }

        try {
            $storage->put($diskPath, $stream);
        } finally {
            fclose($stream);
        }
    }

    private function cleanupWorkDir(string $workDir, RenderSettings $settings): void
    {
        $realWork = realpath($workDir);
        $realTemp = realpath($settings->tempDir);

        if ($realWork === false || $realTemp === false || ! str_starts_with($realWork, $realTemp)) {
            return;
        }

        foreach (glob($realWork.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($realWork);
    }
}
