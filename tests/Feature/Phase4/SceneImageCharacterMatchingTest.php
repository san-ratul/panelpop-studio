<?php

namespace Tests\Feature\Phase4;

use App\AI\Fakes\FakeProviderScenario;
use App\Enums\GenerationJobStatus;
use App\Enums\ProviderCallStatus;
use App\Enums\ProviderCapability;
use App\Enums\SceneStatus;
use App\Models\Asset;
use App\Models\Character;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\ProviderCall;
use App\Models\Scene;
use App\Models\User;
use App\Models\Video;
use App\Services\SceneImageDispatcher;
use Database\Factories\ProviderSettingsFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Character-consistency matching: a scene must attach the reference image of
 * every character it mentions — including SHORT name forms ("Hagrid" for the
 * stored "Rubeus Hagrid") — otherwise the generated image cannot stay
 * consistent with the character's reference sheet.
 */
class SceneImageCharacterMatchingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    private Video $video;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();

        config(['ai.retry.jitter_ratio' => 0.0]);

        Storage::fake('media-private');

        $this->user = User::factory()->create();
        $this->project = Project::factory()->for($this->user)->create([
            'status' => 'planned',
            'visual_style' => 'simple_2d_cartoon',
        ]);
        $this->video = Video::factory()->for($this->project)->create(['status' => 'planned']);

        $this->actingAs($this->user);

        ProviderSettingsFactory::new()
            ->forCapability(ProviderCapability::Image)
            ->asDefault()
            ->withCredentials('test-credential-1234')
            ->create();
        ProviderSettingsFactory::new()
            ->forCapability(ProviderCapability::Text)
            ->asDefault()
            ->withCredentials('test-credential-1234')
            ->create();
    }

    private function addCharacterWithReference(string $name): Character
    {
        $character = Character::factory()->for($this->project)->create([
            'name' => $name,
            'description' => 'A gentle giant with a wild beard.',
            'consistency_notes' => 'Keep his enormous build and wild beard.',
        ]);

        $character->update(['reference_asset_id' => Asset::factory()->for($this->project)->create()->id]);

        return $character;
    }

    private function addScene(int $number, string $imagePrompt, string $background = 'A tidy workshop at night.'): Scene
    {
        return Scene::factory()->for($this->video)->create([
            'number' => $number,
            'image_prompt' => $imagePrompt,
            'background_description' => $background,
            'status' => SceneStatus::Pending->value,
        ]);
    }

    private function requiredIds(Scene $scene): array
    {
        return app(SceneImageDispatcher::class)
            ->requiredCharacters($this->project, $scene)
            ->pluck('id')
            ->all();
    }

    public function test_short_name_mention_matches_the_full_stored_character_name(): void
    {
        $hagrid = $this->addCharacterWithReference('Rubeus Hagrid');
        $this->addCharacterWithReference('Albus Dumbledore');

        // The scene-plan AI writes the short form; the reference must attach.
        $scene = $this->addScene(1, 'Enormous, broad Hagrid, with shaggy dark hair, lands a flying motorcycle.');

        $this->assertSame([$hagrid->id], $this->requiredIds($scene));
    }

    public function test_full_name_mention_still_matches(): void
    {
        $hagrid = $this->addCharacterWithReference('Rubeus Hagrid');

        $scene = $this->addScene(1, 'Rubeus Hagrid waves from the workshop door.');

        $this->assertSame([$hagrid->id], $this->requiredIds($scene));
    }

    public function test_short_name_match_attaches_the_reference_image_to_the_provider_call(): void
    {
        $this->addCharacterWithReference('Rubeus Hagrid');
        $scene = $this->addScene(1, 'Hagrid parks the flying motorcycle on the dark street.');

        $this->post(route('scenes.generate-image', [$this->project, $this->video, $scene]))
            ->assertRedirect();

        $scene->refresh();

        $this->assertSame(SceneStatus::Ready, $scene->status);
        $this->assertSame(GenerationJobStatus::Succeeded, GenerationJob::query()->sole()->status);

        $call = ProviderCall::query()->where('capability', ProviderCapability::Image->value)->sole();

        // The regression: scene prompts with short names used to generate
        // with reference_count = 0 (no consistency).
        $this->assertSame(1, $call->parameters['reference_count']);
    }

    public function test_possessive_short_form_matches(): void
    {
        $hagrid = $this->addCharacterWithReference('Rubeus Hagrid');

        $scene = $this->addScene(1, "Hagrid's eyes glisten with tears beside the motorcycle.");

        $this->assertSame([$hagrid->id], $this->requiredIds($scene));
    }

    public function test_token_shared_by_several_characters_does_not_cross_match(): void
    {
        $harry = $this->addCharacterWithReference('Harry Potter');
        $james = $this->addCharacterWithReference('James Potter');

        // "Potter" is ambiguous between the two characters; "Harry" alone is
        // distinctive. James must NOT be attached for a Harry-only scene.
        $scene = $this->addScene(1, 'Baby Harry Potter sleeps on the doorstep in a blue blanket.');

        $this->assertSame([$harry->id], $this->requiredIds($scene));
        $this->assertNotContains($james->id, $this->requiredIds($scene));
    }

    public function test_mentioning_no_character_attaches_no_references(): void
    {
        $this->addCharacterWithReference('Rubeus Hagrid');

        $scene = $this->addScene(1, 'A quiet suburban street with clipped hedges in daylight.');

        $this->assertSame([], $this->requiredIds($scene));
    }

    public function test_unrelated_characters_are_not_attached(): void
    {
        $hagrid = $this->addCharacterWithReference('Rubeus Hagrid');
        $dumbledore = $this->addCharacterWithReference('Albus Dumbledore');

        $scene = $this->addScene(1, 'Hagrid lands the motorcycle while Dumbledore watches from the streetlamp.');

        $this->assertEqualsCanonicalizing([$hagrid->id, $dumbledore->id], $this->requiredIds($scene));
    }

    public function test_regenerated_scene_with_short_names_succeeds_after_safety_recovery_with_references_attached(): void
    {
        app(FakeProviderScenario::class)->failSafetyTimes(1, ProviderCapability::Image);

        $this->addCharacterWithReference('Rubeus Hagrid');
        $scene = $this->addScene(1, 'Hagrid picks up a bloody knife in the workshop at night.');

        $this->post(route('scenes.generate-image', [$this->project, $this->video, $scene]))
            ->assertRedirect();

        $scene->refresh();
        $job = GenerationJob::query()->sole();

        // The safety recovery ran (one rejected attempt + one rewrite).
        $this->assertSame(GenerationJobStatus::Succeeded, $job->status, (string) $job->error_message);
        $this->assertSame(SceneStatus::Ready, $scene->status, (string) $scene->error_message);

        $calls = ProviderCall::query()->where('capability', ProviderCapability::Image->value)->orderBy('id')->get();

        // First attempt (rejected) and retry both carry the reference.
        $this->assertTrue($calls->every(fn (ProviderCall $call): bool => $call->parameters['reference_count'] === 1));
        $this->assertSame(ProviderCallStatus::Failed->value, $calls->first()->status->value);
        $this->assertSame(ProviderCallStatus::Success->value, $calls->last()->status->value);
    }
}
