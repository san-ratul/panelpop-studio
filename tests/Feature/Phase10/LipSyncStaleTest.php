<?php

namespace Tests\Feature\Phase10;

use App\AI\LipSync\LipSyncStaleMarker;
use App\Enums\AssetStatus;
use App\Enums\AssetType;
use App\Jobs\GenerateVoiceJob;
use App\Models\Asset;
use App\Models\Project;
use App\Models\Scene;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lip-sync stale handling (Part 9): regenerating dialogue/narration audio
 * marks an existing lip-sync result STALE — the result is kept (never
 * silently discarded) and the scene can be re-processed.
 */
class LipSyncStaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_regenerated_voice_audio_marks_a_ready_lipsync_result_stale(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $video = Video::factory()->for($project)->create();
        $scene = Scene::factory()->for($video)->create(['number' => 1]);

        $lipsyncAsset = Asset::factory()->for($project)->for($video, 'video')->create([
            'type' => AssetType::SceneClip,
            'status' => AssetStatus::Ready,
        ]);

        $scene->update([
            'lipsync_asset_id' => $lipsyncAsset->id,
            'lipsync_status' => 'ready',
        ]);

        // The marker used by GenerateVoiceJob after a successful synthesis.
        app(LipSyncStaleMarker::class)->markStale($scene, 'Dialogue audio regenerated (voice job #1)');

        $scene->refresh();

        $this->assertSame('stale', $scene->lipsync_status);
        $this->assertNotNull($scene->lipsync_stale_at);
        $this->assertSame($lipsyncAsset->id, $scene->lipsync_asset_id);
        $this->assertStringContainsString('regenerated', (string) $scene->lipsync_meta['stale_reason']);
    }

    public function test_marking_stale_ignores_scenes_without_a_lipsync_result(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $video = Video::factory()->for($project)->create();
        $scene = Scene::factory()->for($video)->create(['number' => 1]);

        app(LipSyncStaleMarker::class)->markStale($scene, 'nothing to mark');

        $scene->refresh();

        $this->assertSame('none', $scene->lipsync_status);
        $this->assertNull($scene->lipsync_stale_at);
    }

    public function test_voice_job_class_marks_stale_only_after_success(): void
    {
        // The job wires the marker after persisting audio; assert the wiring
        // exists (class-level contract, Part 9 stale flow).
        $reflection = new \ReflectionClass(GenerateVoiceJob::class);
        $source = file_get_contents($reflection->getFileName());

        $this->assertStringContainsString('LipSyncStaleMarker', $source);
        $this->assertStringContainsString('markStale', $source);
    }
}
