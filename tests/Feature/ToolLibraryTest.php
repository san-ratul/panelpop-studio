<?php

namespace Tests\Feature;

use App\AI\Support\ToolRegistry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tool library (AITUBER mission §6B): config-driven tool presets over the
 * shared pipeline, deep-linking into project creation with the preset
 * applied. No tool registers a separate engine.
 */
class ToolLibraryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_index_requires_authentication(): void
    {
        $this->get('/tools')->assertRedirect(route('login'));
    }

    public function test_index_lists_the_configured_tools(): void
    {
        $response = $this->actingAs($this->user)->get('/tools');

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->component('Tools/Index')
            ->has('tools', count(ToolRegistry::options()))
            ->where('tools.0.slug', fn ($slug) => is_string($slug) && $slug !== ''));
    }

    public function test_project_create_applies_a_tool_preset(): void
    {
        $response = $this->actingAs($this->user)->get('/projects/create?tool=ugc-demo-videos');

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->component('Projects/Create')
            ->where('toolPreset.slug', 'ugc-demo-videos')
            ->where('toolPreset.label', 'UGC Demo Videos')
            ->where('toolPreset.visual_style', 'pixel_art')
            ->where('toolPreset.presentation_mode', 'dialogue'));
    }

    public function test_project_create_without_a_tool_has_no_preset(): void
    {
        $this->actingAs($this->user)->get('/projects/create')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Projects/Create')->where('toolPreset', null));

        $this->actingAs($this->user)->get('/projects/create?tool=not-a-real-tool')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('toolPreset', null));
    }

    public function test_ai_story_series_is_listed_in_the_tool_library(): void
    {
        $this->actingAs($this->user)->get('/tools')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tools', fn ($tools): bool => collect($tools)->contains(
                    fn (array $tool): bool => $tool['slug'] === 'ai-story-series'
                        && $tool['label'] === 'AI Story Series'
                        && $tool['category'] === 'story'
                )));
    }

    public function test_project_create_applies_the_ai_story_series_preset(): void
    {
        $this->actingAs($this->user)->get('/projects/create?tool=ai-story-series')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Projects/Create')
                ->where('toolPreset.slug', 'ai-story-series')
                ->where('toolPreset.label', 'AI Story Series')
                ->where('toolPreset.visual_style', 'animated_2d_cartoon')
                ->where('toolPreset.presentation_mode', 'narrator')
                ->where('toolPreset.story_series', true)
                ->where('visualStyles', fn ($styles): bool => collect($styles)->pluck('value')->all()
                    === collect(config('catalog.visual_styles'))->pluck('value')->all()));
    }

    public function test_project_create_filters_visual_styles_to_the_tool_allow_list(): void
    {
        config()->set('tools.tools.kids-storytime.allowed_visual_styles', ['storybook', 'watercolor']);

        $this->actingAs($this->user)->get('/projects/create?tool=kids-storytime')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('visualStyles', fn ($styles): bool => collect($styles)->pluck('value')->all()
                    === ['storybook', 'watercolor']));
    }

    public function test_every_registered_tool_preset_targets_real_pipeline_settings(): void
    {
        $styles = collect(config('catalog.visual_styles'))->pluck('value')->all();
        $modes = ['silent', 'speech_bubbles', 'narrator', 'dialogue'];

        foreach (ToolRegistry::all() as $slug => $tool) {
            $this->assertArrayHasKey('visual_style', $tool, "{$slug} must preset a visual style");
            $this->assertArrayHasKey('presentation_mode', $tool, "{$slug} must preset a presentation mode");
            $this->assertContains($tool['visual_style'], $styles, "{$slug} visual style must exist in config/catalog.php");
            $this->assertContains($tool['presentation_mode'], $modes, "{$slug} presentation mode must be a real mode");

            foreach ($tool['allowed_visual_styles'] ?? [] as $allowedStyle) {
                $this->assertContains($allowedStyle, $styles, "{$slug} allowed visual style must exist in config/catalog.php");
            }
        }
    }
}
