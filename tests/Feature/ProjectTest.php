<?php

namespace Tests\Feature;

use App\Enums\PresentationMode;
use App\Enums\ProjectStatus;
use App\Models\Character;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Story;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as InertiaAssert;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    private function validPayload(array $overrides = []): array
    {
        return [
            'title' => 'The Brave Little Robot',
            'presentation_mode' => 'narrator',
            'target_duration_seconds' => 60,
            'visual_style' => 'simple_2d_cartoon',
            'language' => 'en',
            ...$overrides,
        ];
    }

    public function test_owner_can_create_a_project(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', $this->validPayload());

        $project = Project::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('The Brave Little Robot', $project->title);
        $this->assertSame(PresentationMode::Narrator, $project->presentation_mode);
        $this->assertSame(ProjectStatus::Draft, $project->status);
        $this->assertSame(60, $project->target_duration_seconds);

        $response->assertRedirect(route('videos.index', $project));
    }

    public function test_operation_feedback_is_shared_with_the_frontend(): void
    {
        $user = User::factory()->create();

        // Regression: controllers flash success/warning feedback, but the
        // Inertia middleware must share it as page props for AppLayout to
        // render the banners. Project creation lands on the video workspace.
        $this->actingAs($user)
            ->post('/projects', $this->validPayload())
            ->assertRedirect();

        $project = Project::query()->where('user_id', $user->id)->firstOrFail();

        $this->followingRedirects()
            ->get(route('videos.index', $project))
            ->assertInertia(function (InertiaAssert $page): void {
                $page->component('Videos/Index')
                    ->where('flashSuccess', 'Project created. Create your first video next.')
                    ->where('flashWarning', null);
            });
    }

    public function test_the_project_creation_screen_renders_with_its_props(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('projects.create'))
            ->assertOk()
            ->assertInertia(function (InertiaAssert $page): void {
                $page->component('Projects/Create')
                    ->has('presentationModes', 5);
            });
    }

    public function test_project_creation_rejects_a_20_second_target(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', $this->validPayload([
            'target_duration_seconds' => 20,
        ]));

        $response->assertSessionHasErrors('target_duration_seconds');
        $this->assertSame(0, Project::count());
    }

    public function test_project_creation_rejects_a_120_second_target(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', $this->validPayload([
            'target_duration_seconds' => 120,
        ]));

        $response->assertSessionHasErrors('target_duration_seconds');
        $this->assertSame(0, Project::count());
    }

    public function test_project_creation_accepts_boundary_targets(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', $this->validPayload(['target_duration_seconds' => 30]));
        $this->actingAs($user)->post('/projects', $this->validPayload([
            'title' => 'Second',
            'target_duration_seconds' => 90,
        ]));

        $this->assertSame(2, Project::count());
    }

    public function test_project_creation_rejects_an_invalid_presentation_mode(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', $this->validPayload([
            'presentation_mode' => 'cinematic_3d',
        ]));

        $response->assertSessionHasErrors('presentation_mode');
        $this->assertSame(0, Project::count());
    }

    private function storySeriesPayload(array $overrides = []): array
    {
        return $this->validPayload([
            'visual_style' => 'animated_2d_cartoon',
            'settings' => [
                'tool_preset' => 'ai-story-series',
                'story_idea' => 'A curious robot leaves the workshop and discovers the world.',
                'planned_episodes' => 10,
                'story_continuity' => true,
            ],
            ...$overrides,
        ]);
    }

    public function test_story_series_project_stores_its_settings_and_creates_no_videos(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', $this->storySeriesPayload());

        $project = Project::query()->where('user_id', $user->id)->firstOrFail();

        $this->assertSame('ai-story-series', $project->settings['tool_preset']);
        $this->assertSame('A curious robot leaves the workshop and discovers the world.', $project->settings['story_idea']);
        $this->assertSame(10, $project->settings['planned_episodes']);
        $this->assertTrue((bool) $project->settings['story_continuity']);

        // The planned episode count never pre-generates videos: creation
        // must not trigger the generation pipeline.
        $this->assertSame(0, Video::count());
    }

    public function test_story_series_requires_a_story_idea(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', $this->storySeriesPayload([
            'settings' => [
                'tool_preset' => 'ai-story-series',
                'planned_episodes' => 10,
                'story_continuity' => true,
            ],
        ]));

        $response->assertSessionHasErrors('settings.story_idea');
        $this->assertSame(0, Project::count());
    }

    public function test_story_series_rejects_an_episode_count_outside_1_to_100(): void
    {
        $user = User::factory()->create();

        foreach ([0, 101] as $episodes) {
            $this->actingAs($user)->post('/projects', $this->storySeriesPayload([
                'settings' => [
                    'tool_preset' => 'ai-story-series',
                    'story_idea' => 'A robot story.',
                    'planned_episodes' => $episodes,
                    'story_continuity' => true,
                ],
            ]))->assertSessionHasErrors('settings.planned_episodes');
        }

        $this->assertSame(0, Project::count());
    }

    public function test_story_series_accepts_boundary_episode_counts(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', $this->storySeriesPayload());
        $this->actingAs($user)->post('/projects', $this->storySeriesPayload([
            'title' => 'Second series',
            'settings' => [
                'tool_preset' => 'ai-story-series',
                'story_idea' => 'A second robot story.',
                'planned_episodes' => 100,
                'story_continuity' => false,
            ],
        ]));

        $this->assertSame(2, Project::count());
    }

    public function test_story_series_rejects_a_visual_style_outside_the_tool_allow_list(): void
    {
        config()->set('tools.tools.ai-story-series.allowed_visual_styles', ['animated_2d_cartoon']);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', $this->storySeriesPayload([
            'visual_style' => 'pixel_art',
        ]));

        $response->assertSessionHasErrors('visual_style');
        $this->assertSame(0, Project::count());
    }

    public function test_other_tools_are_not_subject_to_story_series_validation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', $this->validPayload());

        $project = Project::query()->where('user_id', $user->id)->firstOrFail();

        $this->assertNull($project->settings);
    }

    public function test_owner_can_update_the_project(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();

        $response = $this->actingAs($user)->patch(route('projects.update', $project), $this->validPayload([
            'presentation_mode' => 'speech_bubbles',
            'target_duration_seconds' => 45,
        ]));

        $response->assertRedirect(route('dashboard'));
        $project->refresh();
        $this->assertSame(PresentationMode::SpeechBubbles, $project->presentation_mode);
        $this->assertSame(45, $project->target_duration_seconds);
    }

    public function test_owner_can_delete_the_project_and_all_domain_rows_cascade(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $video = $this->makeVideo($project);
        Story::factory()->for($video)->create();
        Scene::factory()->for($video)->create();
        Character::factory()->for($project)->create();

        $response = $this->actingAs($user)->delete(route('projects.destroy', $project));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame(0, Project::count());
        $this->assertSame(0, Video::count());
        $this->assertSame(0, Story::count());
        $this->assertSame(0, Scene::count());
        $this->assertSame(0, Character::count());
    }

    public function test_another_user_cannot_update_or_delete_a_project(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = Project::factory()->for($owner)->create();

        $this->actingAs($intruder)
            ->patch(route('projects.update', $project), $this->validPayload())
            ->assertForbidden();

        $this->actingAs($intruder)
            ->delete(route('projects.destroy', $project))
            ->assertForbidden();

        $this->actingAs($intruder)
            ->get(route('projects.edit', $project))
            ->assertForbidden();

        $this->assertTrue($project->refresh()->exists);
    }

    public function test_dashboard_lists_project_cards_with_status(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $this->makeVideo($project, ['status' => 'story_ready']);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertInertia(
            fn ($page) => $page->component('Dashboard')
                ->where('projects.0.id', $project->id)
                ->where('projects.0.status', 'story_ready')
                ->where('projects.0.video_count', 1)
        );
    }
}
