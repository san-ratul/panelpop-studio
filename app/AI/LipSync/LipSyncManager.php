<?php

namespace App\AI\LipSync;

use App\Enums\AssetStatus;
use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\Scene;
use App\Services\Gpu\GpuResourceManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Scene lip-sync orchestration: processes a scene's video clip against its
 * dialogue/narration audio through the lip-sync provider and stores the
 * result as a NEW asset (the original video is never overwritten).
 *
 * Stale handling: when dialogue/narration audio for a scene is replaced or
 * regenerated after a lip-sync result exists, the result is marked STALE
 * (lipsync_stale_at) — never silently deleted — and can be regenerated.
 */
final class LipSyncManager
{
    public function __construct(
        private readonly LipSyncProvider $provider,
        private readonly GpuResourceManager $gpu,
    ) {}

    public function health(): array
    {
        return $this->provider->health();
    }

    public function processScene(Scene $scene): Asset
    {
        $videoAsset = $scene->videoAsset()->first();
        $audioAsset = $this->dialogueAudio($scene);

        if ($videoAsset === null) {
            throw new \RuntimeException('The scene has no video clip to lip-sync. Generate the scene video first.');
        }

        if ($audioAsset === null) {
            throw new \RuntimeException('The scene has no dialogue or narration audio to drive the lip sync. Generate the audio first.');
        }

        // Duration alignment check: the audio must cover the clip (within
        // tolerance) or the result would drift; report the mismatch.
        $videoDuration = $videoAsset->meta['duration_ms'] ?? null;
        $audioDuration = $audioAsset->meta['duration_ms'] ?? null;

        $meta = [
            'provider' => 'musetalk',
            'video_asset_id' => $videoAsset->id,
            'audio_asset_id' => $audioAsset->id,
            'processed_at' => now()->toIso8601String(),
            'duration_warning' => null,
        ];

        if (is_int($videoDuration) && is_int($audioDuration) && $videoDuration > 0) {
            $drift = abs($audioDuration - $videoDuration) / $videoDuration;

            if ($drift > 0.15) {
                $meta['duration_warning'] = sprintf(
                    'Audio (%.2fs) and video (%.2fs) lengths differ by %.0f%%; the lip-sync output is trimmed to the video length.',
                    $audioDuration / 1000,
                    $videoDuration / 1000,
                    $drift * 100,
                );
            }
        }

        $result = $this->gpu->run('lipsync', fn (): array => $this->provider->process(
            $videoAsset->disk,
            $videoAsset->path,
            $audioAsset->disk,
            $audioAsset->path,
        ));

        $disk = (string) config('ai.artifact_disk');
        $path = sprintf('lipsync/scene-%d/%s.mp4', $scene->id, Str::ulid());

        Storage::disk($disk)->put($path, $result['bytes']);

        return DB::transaction(function () use ($scene, $disk, $path, $result, $meta): Asset {
            $asset = Asset::query()->create([
                'project_id' => $scene->video->project_id,
                'video_id' => $scene->video_id,
                'type' => AssetType::SceneClip,
                'disk' => $disk,
                'path' => $path,
                'original_filename' => basename($path),
                'mime' => $result['mime'],
                'size_bytes' => strlen($result['bytes']),
                'meta' => $meta,
                'status' => AssetStatus::Ready,
            ]);

            $scene->update([
                'lipsync_asset_id' => $asset->id,
                'lipsync_status' => 'ready',
                'lipsync_stale_at' => null,
                'lipsync_meta' => $meta,
            ]);

            return $asset;
        });
    }

    /**
     * Marks an existing lip-sync result stale (audio replaced/regenerated).
     * The previous result stays available until a regeneration succeeds.
     */
    public function markSceneStale(Scene $scene, string $reason): void
    {
        app(LipSyncStaleMarker::class)->markStale($scene, $reason);
    }

    private function dialogueAudio(Scene $scene): ?Asset
    {
        $line = $scene->dialogueLines()->whereNotNull('audio_asset_id')->first();

        return $line?->audioAsset ?? $scene->narrationAudioAsset()->first();
    }
}
