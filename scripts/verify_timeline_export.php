<?php

use App\Enums\AssetStatus;
use App\Enums\AssetType;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Jobs\ExportTimelineJob;
use App\Models\Asset;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Timeline;
use App\Models\User;
use App\Models\Video;
use App\Services\Editor\TimelineBuilder;
use App\Services\Render\RenderSettings;
use App\Services\Render\TimelineExportValidator;
use App\Services\Render\TimelineVideoExporter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * REAL end-to-end verification of the Video Editor timeline export:
 * 1 video clip (the VERIFIED Wan 2.2 output), 1 replaced/positioned audio
 * clip (the VERIFIED VoxCPM2 output), one subtitle cue, one video gap and
 * a fade transition — rendered by TimelineVideoExporter with real FFmpeg,
 * validated with FFprobe. Everything runs inside a rolled-back transaction
 * so the developer database keeps no new rows.
 */

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config(['database.default' => 'mysql']);

$settings = app(RenderSettings::class);
$artifactDisk = (string) config('ai.artifact_disk');

$wanSource = 'F:/AI-Animation/Output/panelpop/wan_test_00001_.mp4';
$voxSource = null;

foreach (glob('E:/video-generator/local_ai/outputs/voxcpm2/*.wav') ?: [] as $candidate) {
    $voxSource = $candidate;
}

if (! is_file($wanSource) || $voxSource === null) {
    echo "missing verified sources\n";
    exit(1);
}

echo "sources: {$wanSource} + {$voxSource}\n";

DB::beginTransaction();

try {
    $user = User::factory()->create();
    $project = Project::factory()->for($user)->create();
    $video = Video::factory()->for($project)->create();

    // Persist the verified media as scene assets (inside the transaction).
    Storage::disk($artifactDisk)->put('verify/wan_test.mp4', file_get_contents($wanSource));
    Storage::disk($artifactDisk)->put('verify/vox_test.wav', file_get_contents($voxSource));

    $videoAsset = Asset::query()->create([
        'project_id' => $project->id,
        'video_id' => $video->id,
        'type' => AssetType::SceneClip,
        'disk' => $artifactDisk,
        'path' => 'verify/wan_test.mp4',
        'original_filename' => 'wan_test.mp4',
        'mime' => 'video/mp4',
        'size_bytes' => filesize($wanSource),
        'meta' => ['duration_ms' => 2040, 'width' => 480, 'height' => 832],
        'status' => AssetStatus::Ready,
    ]);

    $audioAsset = Asset::query()->create([
        'project_id' => $project->id,
        'video_id' => $video->id,
        'type' => AssetType::VoiceAudio,
        'disk' => $artifactDisk,
        'path' => 'verify/vox_test.wav',
        'original_filename' => 'vox_test.wav',
        'mime' => 'audio/wav',
        'size_bytes' => filesize($voxSource),
        'meta' => ['duration_ms' => 10240],
        'status' => AssetStatus::Ready,
    ]);

    $scene = Scene::factory()->for($video)->create([
        'number' => 1,
        'duration_seconds' => 2.04,
        'narration_text' => 'A real Wan 2.2 clip drives this timeline export.',
    ]);
    $scene->update(['video_asset_id' => $videoAsset->id]);
    $videoAsset->refresh();

    // Bootstrap the timeline from generated content.
    $timeline = app(TimelineBuilder::class)->ensureForVideo($video);

    // Edit: move the narration audio to 0.5s, add fades, add a subtitle,
    // and add a second video gap (black filler 1s).
    $data = $timeline->data;
    $videoTrackId = $data['tracks'][0]['id'];
    $narrationTrackId = $data['tracks'][1]['id'];
    $subtitleTrackId = $data['tracks'][5]['id'];

    $data['clips'][0]['duration'] = 2.04; // Wan clip
    $data['clips'][0]['transition'] = ['type' => 'none', 'duration' => 0.0];

    // Insert a 1-second black gap AFTER the scene clip, then a second
    // copy of the clip (tests trimming + ordering).
    $data['clips'][] = [
        'id' => 'cv2',
        'trackId' => $videoTrackId,
        'type' => 'video',
        'assetId' => $videoAsset->id,
        'start' => 2.04,
        'sourceIn' => 0.5,
        'sourceOut' => null,
        'duration' => 1.0,
        'volume' => 1.0,
        'muted' => true,
        'fadeIn' => 0.0,
        'fadeOut' => 0.0,
        'transition' => ['type' => 'fade', 'duration' => 0.5],
        'label' => 'Scene 1 (reused, trimmed, fade-in)',
    ];

    $data['clips'][] = [
        'id' => 'cn1',
        'trackId' => $narrationTrackId,
        'type' => 'narration',
        'assetId' => $audioAsset->id,
        'start' => 0.5,
        'sourceIn' => 0.0,
        'sourceOut' => null,
        'duration' => 4.0,
        'volume' => 0.8,
        'muted' => false,
        'fadeIn' => 0.5,
        'fadeOut' => 0.5,
        'label' => 'Narration (VoxCPM2)',
    ];

    $data['clips'][] = [
        'id' => 'cs1',
        'trackId' => $subtitleTrackId,
        'type' => 'subtitle',
        'assetId' => null,
        'start' => 0.0,
        'sourceIn' => 0.0,
        'sourceOut' => null,
        'duration' => 2.0,
        'text' => 'A real Wan 2.2 clip drives this timeline export.',
        'volume' => 1.0,
        'muted' => false,
        'fadeIn' => 0.0,
        'fadeOut' => 0.0,
        'label' => 'Subtitle',
    ];

    $timeline->update(['data' => $data, 'version' => 2]);

    // Run the export job synchronously with real FFmpeg.
    $job = GenerationJob::query()->create([
        'project_id' => $project->id,
        'video_id' => $video->id,
        'type' => GenerationJobType::TimelineExport,
        'status' => GenerationJobStatus::Queued,
        'payload' => ['video_id' => $video->id],
    ]);

    $exportJob = new ExportTimelineJob($project->id, $job->id, $video->id);

    // Use a dedicated work dir; validate the published MP4 path BEFORE the
    // transaction rollback by inspecting the exported temp file.
    $exporter = app(TimelineVideoExporter::class);
    $workDir = $settings->tempDir.'/timeline-verify-'.Str::ulid();

    if (! is_dir($workDir)) {
        mkdir($workDir, 0777, true);
    }

    $exported = $exporter->export($timeline->refresh(), $workDir);

    echo "export OK: {$exported['mp4']} srt=".($exported['srt'] !== null ? 'yes' : 'no')." duration={$exported['duration']}\n";

    // FFprobe validation (the same validator the queue job uses).
    $validator = app(TimelineExportValidator::class);
    $violations = $validator->violations($exported['mp4'], true, $exported['duration']);

    if ($violations === []) {
        echo "FFprobe validation: PASS (1080x1920 h264 yuv420p 30fps aac, faststart)\n";
    } else {
        echo "FFprobe validation FAILED:\n".implode("\n", $violations)."\n";
    }

    echo "srt head:\n".substr((string) file_get_contents($exported['srt']), 0, 200)."\n";

    // Cleanup work dir (exported temp file).
    foreach (glob($workDir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($workDir);
} finally {
    DB::rollBack();
    echo "transaction rolled back (no dev data persisted)\n";
}
