<?php

namespace Tests\Feature\Phase10;

use App\Enums\AssetStatus;
use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Timeline;
use App\Models\User;
use App\Models\Video;
use App\Services\Editor\TimelineBuilder;
use App\Services\Editor\TimelinePersistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Video Editor acceptance (Part 12): timeline bootstrap from generated
 * content, safe persistence with optimistic versioning, structural
 * validation, and asset-ownership enforcement.
 */
class TimelineEditorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    private Video $video;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->project = Project::factory()->for($this->user)->create();
        $this->video = Video::factory()->for($this->project)->create();

        $this->actingAs($this->user);
    }

    private function addSceneWithImage(): Asset
    {
        $imageAsset = Asset::factory()->for($this->project)->create([
            'type' => AssetType::SceneImage,
            'status' => AssetStatus::Ready,
        ]);

        Scene::factory()->for($this->video)->create([
            'number' => 1,
            'duration_seconds' => 3.5,
            'image_asset_id' => $imageAsset->id,
            'narration_text' => 'A tidy workshop at night.',
        ]);

        return $imageAsset;
    }

    private function addSceneWithImageCaptureId(): int
    {
        $imageAsset = Asset::factory()->for($this->project)->create([
            'type' => AssetType::SceneImage,
            'status' => AssetStatus::Ready,
        ]);

        $scene = Scene::factory()->for($this->video)->create([
            'number' => 1,
            'duration_seconds' => 3.5,
            'image_asset_id' => $imageAsset->id,
            'narration_text' => 'A tidy workshop at night.',
        ]);

        return $scene->id;
    }

    public function test_opening_the_editor_bootstraps_a_timeline_from_generated_content(): void
    {
        $imageAsset = $this->addSceneWithImage();
        $sceneId = Scene::query()->first()->id;

        $this->get(route('editor.show', [$this->project, $this->video]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Editor/Show'));

        $timeline = Timeline::query()->where('video_id', $this->video->id)->first();

        $this->assertNotNull($timeline);

        $data = $timeline->data;
        $trackTypes = array_column($data['tracks'], 'type');

        $this->assertSame(['video', 'narration', 'dialogue', 'music', 'sfx', 'subtitle'], $trackTypes);

        // The scene's still clip sits on the video track at t=0.
        $videoClip = $data['clips'][0];
        $this->assertSame('still', $videoClip['type']);
        $this->assertSame($imageAsset->id, $videoClip['assetId']);
        $this->assertEqualsWithDelta(0.0, $videoClip['start'], 0.01);
        $this->assertEqualsWithDelta(3.5, $videoClip['duration'], 0.01);

        // Subtitle cue from the narration text.
        $subtitle = $data['clips'][1];
        $this->assertSame('subtitle', $subtitle['type']);
        $this->assertStringContainsString('workshop', $subtitle['text']);

        // Original media untouched (non-destructive editing).
        $this->assertDatabaseHas('scenes', ['id' => $sceneId, 'lipsync_status' => 'none']);
    }

    public function test_saving_increments_the_version_and_restores_after_reload(): void
    {
        $this->addSceneWithImage();
        app(TimelineBuilder::class)->ensureForVideo($this->video);
        $timeline = Timeline::query()->where('video_id', $this->video->id)->first();
        $data = $timeline->data;

        // Move a clip.
        $data['clips'][0]['start'] = 4.0;

        $response = $this->patchJson(route('editor.timeline.update', [$this->project, $this->video]), [
            'data' => $data,
            'version' => $timeline->version,
        ]);

        $response->assertOk();
        $this->assertSame($timeline->version + 1, $response->json('version'));

        $this->get(route('editor.show', [$this->project, $this->video]));

        $fresh = Timeline::query()->where('video_id', $this->video->id)->first();
        $this->assertEqualsWithDelta(4.0, $fresh->data['clips'][0]['start'], 0.001);
        $this->assertSame($timeline->version + 1, $fresh->version);
    }

    public function test_a_stale_version_save_is_rejected_with_a_conflict(): void
    {
        $this->addSceneWithImage();
        app(TimelineBuilder::class)->ensureForVideo($this->video);
        $timeline = Timeline::query()->where('video_id', $this->video->id)->first();

        $data = $timeline->data;
        $data['clips'][0]['start'] = 2.0;

        // First save (bumps the version).
        $this->patchJson(route('editor.timeline.update', [$this->project, $this->video]), [
            'data' => $data,
            'version' => $timeline->version,
        ])->assertOk();

        // Second save with the OLD version → 409 conflict.
        $this->patchJson(route('editor.timeline.update', [$this->project, $this->video]), [
            'data' => $data,
            'version' => $timeline->version,
        ])->assertStatus(409);
    }

    public function test_invalid_payloads_are_rejected(): void
    {
        $this->addSceneWithImage();
        app(TimelineBuilder::class)->ensureForVideo($this->video);
        $timeline = Timeline::query()->where('video_id', $this->video->id)->first();

        $data = $timeline->data;
        $data['tracks'][0]['type'] = 'holographic';

        $this->patchJson(route('editor.timeline.update', [$this->project, $this->video]), [
            'data' => $data,
            'version' => $timeline->version,
        ])->assertStatus(422);
    }

    public function test_clips_must_reference_assets_inside_the_project(): void
    {
        $otherProject = Project::factory()->for($this->user)->create();
        $foreignAsset = Asset::factory()->for($otherProject)->create([
            'type' => AssetType::SceneClip,
            'status' => AssetStatus::Ready,
        ]);

        $this->addSceneWithImage();
        app(TimelineBuilder::class)->ensureForVideo($this->video);
        $timeline = Timeline::query()->where('video_id', $this->video->id)->first();

        $data = $timeline->data;
        $videoTrack = $data['tracks'][0];

        $data['clips'][] = [
            'id' => 'cforeign',
            'trackId' => $videoTrack['id'],
            'type' => 'video',
            'assetId' => $foreignAsset->id,
            'start' => 10.0,
            'sourceIn' => 0,
            'sourceOut' => null,
            'duration' => 2.0,
            'volume' => 1.0,
            'muted' => false,
            'fadeIn' => 0,
            'fadeOut' => 0,
        ];

        $this->patchJson(route('editor.timeline.update', [$this->project, $this->video]), [
            'data' => $data,
            'version' => $timeline->version,
        ])->assertStatus(422);
    }

    public function test_another_user_cannot_open_or_save_the_editor(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other);

        $this->get(route('editor.show', [$this->project, $this->video]))->assertForbidden();

        $this->patchJson(route('editor.timeline.update', [$this->project, $this->video]), [
            'data' => ['tracks' => [], 'clips' => []],
            'version' => 1,
        ])->assertForbidden();
    }

    public function test_the_validation_service_normalizes_bounds(): void
    {
        $persist = app(TimelinePersistService::class);
        $asset = Asset::factory()->for($this->project)->create([
            'type' => AssetType::SceneClip,
            'status' => AssetStatus::Ready,
        ]);

        $data = $persist->validate($this->project, [
            'tracks' => [
                ['id' => 't1', 'type' => 'video', 'name' => '', 'order' => 0],
            ],
            'clips' => [
                [
                    'id' => 'c1',
                    'trackId' => 't1',
                    'type' => 'video',
                    'assetId' => $asset->id,
                    'start' => -5.0,
                    'duration' => 99999.0,
                    'volume' => 42.0,
                    'muted' => 'yes',
                    'fadeIn' => 10.0,
                    'fadeOut' => -1.0,
                ],
            ],
        ]);

        $clip = $data['clips'][0];

        $this->assertSame(0.0, $clip['start']);
        $this->assertSame(3600.0, $clip['duration']);
        $this->assertSame(2.0, $clip['volume']);
        $this->assertTrue($clip['muted']);
        $this->assertSame(10.0, $clip['fadeIn']);
        $this->assertSame(0.0, $clip['fadeOut']);
    }
}
