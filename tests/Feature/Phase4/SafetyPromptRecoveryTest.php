<?php

namespace Tests\Feature\Phase4;

use App\AI\Exceptions\ProviderAuthException;
use App\AI\Fakes\FakeProviderScenario;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Enums\ProjectStatus;
use App\Enums\ProviderCallStatus;
use App\Enums\ProviderCapability;
use App\Enums\ProviderOperation;
use App\Enums\SceneStatus;
use App\Models\Asset;
use App\Models\Character;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\ProviderCall;
use App\Models\Scene;
use App\Models\User;
use App\Models\Video;
use Database\Factories\ProviderSettingsFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as InertiaAssert;
use Tests\TestCase;

/**
 * Safety Prompt Recovery: when the image provider rejects a prompt for
 * safety/policy reasons, the configured text provider rewrites the prompt and
 * generation is retried (max 2 rewrites). Non-safety errors never rewrite;
 * prompt history is audited on the job row and the produced asset.
 */
class SafetyPromptRecoveryTest extends TestCase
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
            'status' => ProjectStatus::Planned,
            'visual_style' => 'simple_2d_cartoon',
        ]);
        $this->video = Video::factory()->for($this->project)->create(['status' => 'planned']);

        $this->actingAs($this->user);

        // Both the image provider (the one being recovered) and the text
        // provider (the rewriter) are the deterministic fakes.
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

    private function addCharacter(string $name = 'Robby the robot'): Character
    {
        $character = Character::factory()->for($this->project)->create([
            'name' => $name,
            'description' => 'A small round robot with painted panels.',
            'consistency_notes' => 'Warm orange paint, rounded shapes.',
        ]);

        $character->update(['reference_asset_id' => Asset::factory()->for($this->project)->create()->id]);

        return $character;
    }

    private function addScene(int $number, string $imagePrompt): Scene
    {
        return Scene::factory()->for($this->video)->create([
            'number' => $number,
            'image_prompt' => $imagePrompt,
            'background_description' => 'A tidy workshop at night.',
            'status' => SceneStatus::Pending->value,
        ]);
    }

    private function imageCalls(): int
    {
        return ProviderCall::query()->where('capability', ProviderCapability::Image->value)->count();
    }

    private function rewriteCalls(?string $status = null): int
    {
        $query = ProviderCall::query()->where('operation', ProviderOperation::PromptSafetyRewrite->value);

        return $status === null ? $query->count() : $query->where('status', $status)->count();
    }

    public function test_scene_image_safety_rejection_is_rewritten_and_recovered(): void
    {
        app(FakeProviderScenario::class)->failSafetyTimes(1, ProviderCapability::Image);

        $this->addCharacter('Robby the robot');
        $scene = $this->addScene(1, 'Robby the robot picks up a bloody knife in the workshop at night.');

        $this->post(route('scenes.generate-image', [$this->project, $this->video, $scene]))
            ->assertRedirect();

        $scene->refresh();

        // The recovery succeeded: the scene is ready with its image.
        $this->assertSame(SceneStatus::Ready, $scene->status);
        $this->assertNotNull($scene->image_asset_id);
        $this->assertNull($scene->error_message);

        $job = GenerationJob::query()->where('type', GenerationJobType::SceneImage->value)->sole();

        $this->assertSame(GenerationJobStatus::Succeeded, $job->status);
        $this->assertTrue($job->result['safety_recovery']['adjusted']);
        $this->assertSame(1, $job->result['safety_recovery']['rewrites']);
        $this->assertStringContainsString('bloody knife', $job->result['safety_recovery']['original_prompt']);
        $this->assertStringNotContainsString('bloody', (string) $job->result['safety_recovery']['final_prompt']);
        $this->assertStringContainsString('wooden tool', (string) $job->result['safety_recovery']['final_prompt']);

        // Audit history: one rejection, one rewrite.
        $history = $job->result['safety_recovery']['history'];
        $this->assertSame('image_rejected', $history[0]['type']);
        $this->assertSame('prompt_rewritten', $history[1]['type']);

        // Provider ledger: one failed image call, one rewrite call, one
        // successful image retry.
        $this->assertSame(2, $this->imageCalls());
        $this->assertSame(1, $this->rewriteCalls(ProviderCallStatus::Success->value));

        $failed = ProviderCall::query()->where('capability', ProviderCapability::Image->value)->where('status', ProviderCallStatus::Failed->value)->sole();

        $this->assertSame(ProviderOperation::SceneImage, $failed->operation);

        // The produced asset carries the recovery summary for the UI.
        $asset = $scene->imageAsset;

        $this->assertTrue($asset->meta['safety_recovery']['adjusted']);
        $this->assertStringContainsString('wooden tool', $asset->meta['safety_recovery']['final_prompt']);

        // The scene's own content is never modified by the recovery.
        $this->assertSame('Robby the robot picks up a bloody knife in the workshop at night.', $scene->image_prompt);
    }

    public function test_storyboard_page_shows_the_safety_adjustment_indicator_and_prompts(): void
    {
        app(FakeProviderScenario::class)->failSafetyTimes(1, ProviderCapability::Image);

        $this->addCharacter('Robby the robot');
        $scene = $this->addScene(1, 'Robby the robot picks up a bloody knife in the workshop at night.');

        $this->post(route('scenes.generate-image', [$this->project, $this->video, $scene]))->assertRedirect();

        $this->get(route('storyboard.show', [$this->project, $this->video]))
            ->assertOk()
            ->assertInertia(function (InertiaAssert $page): void {
                $page->component('Storyboard/Show')
                    ->where('scenes.0.status', 'ready')
                    ->where('scenes.0.image_prompt_adjusted', true)
                    ->where('scenes.0.original_image_prompt', fn (mixed $prompt): bool => is_string($prompt) && str_contains($prompt, 'bloody knife'))
                    ->where('scenes.0.adjusted_image_prompt', fn (mixed $prompt): bool => is_string($prompt) && str_contains($prompt, 'wooden tool'))
                    ->where('imageJobs.0.result.safety_recovery.adjusted', true);
            });
    }

    public function test_scene_image_repeated_safety_rejection_fails_after_two_rewrites(): void
    {
        app(FakeProviderScenario::class)->failSafety(ProviderCapability::Image);

        $this->addCharacter('Robby the robot');
        $scene = $this->addScene(1, 'Robby the robot picks up a bloody knife in the workshop at night.');

        $this->post(route('scenes.generate-image', [$this->project, $this->video, $scene]))
            ->assertRedirect();

        $scene->refresh();
        $job = GenerationJob::query()->where('type', GenerationJobType::SceneImage->value)->sole();

        // Final failure after exactly 2 rewrites: 3 image attempts, 2 rewrites.
        $this->assertSame(GenerationJobStatus::Failed, $job->status);
        $this->assertStringContainsString(
            'after 2 automatic prompt adjustment',
            (string) $job->error_message,
        );
        $this->assertStringContainsString('Edit the image prompt and try again', (string) $job->error_message);

        $recovery = $job->result['safety_recovery'];

        $this->assertSame(2, $recovery['rewrites']);
        $this->assertSame(3, count(array_filter($recovery['history'], fn (array $event): bool => $event['type'] === 'image_rejected')));
        $this->assertSame(2, count(array_filter($recovery['history'], fn (array $event): bool => $event['type'] === 'prompt_rewritten')));

        $this->assertSame(3, $this->imageCalls());
        $this->assertSame(2, $this->rewriteCalls());
        $this->assertSame(SceneStatus::Failed, $scene->status);
        $this->assertNull($scene->image_asset_id);

        // The failed record and prompt history are preserved, and the scene
        // content is untouched.
        $this->assertSame('Robby the robot picks up a bloody knife in the workshop at night.', $scene->image_prompt);
        $this->assertNotNull($job->result['safety_recovery']['original_prompt']);
    }

    public function test_non_safety_error_does_not_trigger_prompt_rewriting(): void
    {
        app(FakeProviderScenario::class)->failAuth(ProviderCapability::Image);

        $this->addCharacter('Robby the robot');
        $scene = $this->addScene(1, 'Robby the robot paints a glowing panel at night.');

        $this->post(route('scenes.generate-image', [$this->project, $this->video, $scene]))
            ->assertRedirect();

        $job = GenerationJob::query()->where('type', GenerationJobType::SceneImage->value)->sole();

        // Auth failure path is unchanged: no rewrite, no recovery history.
        $this->assertSame(GenerationJobStatus::Failed, $job->status);
        $this->assertNull($job->result['safety_recovery'] ?? null);
        $this->assertSame(1, $this->imageCalls());
        $this->assertSame(0, $this->rewriteCalls());
        $this->assertSame(ProviderAuthException::class, $job->error_class);
        $this->assertSame(SceneStatus::Failed, $scene->refresh()->status);
    }

    public function test_character_reference_safety_rejection_is_rewritten_and_recovered(): void
    {
        app(FakeProviderScenario::class)->failSafetyTimes(1, ProviderCapability::Image);

        $character = Character::factory()->for($this->project)->create([
            'name' => 'Rubeus Hagrid',
            'description' => 'A giant gamekeeper holding a knife with a wild black beard.',
        ]);

        $this->post(route('characters.generate-reference', [$this->project, $character]))
            ->assertRedirect();

        $character->refresh();

        $this->assertNotNull($character->reference_asset_id);

        $job = GenerationJob::query()->where('type', GenerationJobType::CharacterReference->value)->sole();

        $this->assertSame(GenerationJobStatus::Succeeded, $job->status);
        $this->assertTrue($job->result['safety_recovery']['adjusted']);
        $this->assertSame(1, $job->result['safety_recovery']['rewrites']);

        // Protected name and risky wording are gone from the adjusted prompt.
        $final = (string) $job->result['safety_recovery']['final_prompt'];

        $this->assertStringNotContainsString('Hagrid', $final);
        $this->assertStringContainsString('kindly giant gamekeeper', $final);
        $this->assertStringNotContainsString('knife', $final);

        $this->assertSame(2, $this->imageCalls());
        $this->assertSame(1, $this->rewriteCalls());
    }

    public function test_character_reference_repeated_safety_rejection_fails(): void
    {
        app(FakeProviderScenario::class)->failSafety(ProviderCapability::Image);

        $character = Character::factory()->for($this->project)->create([
            'name' => 'Rubeus Hagrid',
            'description' => 'A giant gamekeeper with a wild black beard.',
        ]);

        $this->post(route('characters.generate-reference', [$this->project, $character]))
            ->assertRedirect();

        $character->refresh();

        // The character stays unlinked; the failed job keeps the history.
        $this->assertNull($character->reference_asset_id);
        $this->assertSame(0, Asset::query()->count());

        $job = GenerationJob::query()->where('type', GenerationJobType::CharacterReference->value)->sole();

        $this->assertSame(GenerationJobStatus::Failed, $job->status);
        $this->assertStringContainsString(
            'after 2 automatic prompt adjustment',
            (string) $job->error_message,
        );
        $this->assertSame(2, $job->result['safety_recovery']['rewrites']);
        $this->assertSame(3, $this->imageCalls());
        $this->assertSame(2, $this->rewriteCalls());
    }

    public function test_rewrite_provider_failure_fails_the_job_and_preserves_history(): void
    {
        app(FakeProviderScenario::class)->failSafetyTimes(1, ProviderCapability::Image);
        app(FakeProviderScenario::class)->failAuth(ProviderCapability::Text);

        $this->addCharacter('Robby the robot');
        $scene = $this->addScene(1, 'Robby the robot picks up a bloody knife in the workshop at night.');

        $this->post(route('scenes.generate-image', [$this->project, $this->video, $scene]))
            ->assertRedirect();

        $job = GenerationJob::query()->where('type', GenerationJobType::SceneImage->value)->sole();

        // The rewrite itself failed: the job records the rewrite failure with
        // the prompt history intact (nothing silently discarded).
        $this->assertSame(GenerationJobStatus::Failed, $job->status);
        $this->assertStringContainsString(
            'automatic prompt adjustment failed',
            (string) $job->error_message,
        );

        $history = $job->result['safety_recovery']['history'];

        $this->assertSame('image_rejected', $history[0]['type']);
        $this->assertSame('rewrite_failed', $history[1]['type']);
        $this->assertSame(ProviderAuthException::class, $history[1]['error_class']);
        $this->assertSame(SceneStatus::Failed, $scene->refresh()->status);
    }

    public function test_manual_prompt_override_is_used_and_recorded_for_scenes(): void
    {
        $this->addCharacter('Robby the robot');
        $scene = $this->addScene(1, 'Robby the robot paints a glowing panel at night.');

        $this->post(route('scenes.generate-image', [$this->project, $this->video, $scene]), [
            'image_prompt' => 'Custom safe prompt text',
        ])->assertRedirect();

        $job = GenerationJob::query()->where('type', GenerationJobType::SceneImage->value)->sole();

        $this->assertSame(GenerationJobStatus::Succeeded, $job->status);
        $this->assertSame('Custom safe prompt text', $job->payload['prompt_override']);

        // The image call was made with exactly the user-supplied prompt.
        $call = ProviderCall::query()->where('capability', ProviderCapability::Image->value)->sole();

        $this->assertSame(mb_strlen('Custom safe prompt text'), $call->parameters['prompt_chars']);
        $this->assertSame(SceneStatus::Ready, $scene->refresh()->status);
    }

    public function test_manual_prompt_override_is_used_and_recorded_for_character_references(): void
    {
        $character = Character::factory()->for($this->project)->create([
            'name' => 'Robby the robot',
            'description' => 'A small round robot with painted panels.',
        ]);

        $this->post(route('characters.generate-reference', [$this->project, $character]), [
            'prompt' => 'Custom robot reference prompt',
        ])->assertRedirect();

        $job = GenerationJob::query()->where('type', GenerationJobType::CharacterReference->value)->sole();

        $this->assertSame(GenerationJobStatus::Succeeded, $job->status);
        $this->assertSame('Custom robot reference prompt', $job->payload['prompt_override']);

        $call = ProviderCall::query()->where('capability', ProviderCapability::Image->value)->sole();

        $this->assertSame(mb_strlen('Custom robot reference prompt'), $call->parameters['prompt_chars']);
        $this->assertNotNull($character->refresh()->reference_asset_id);
    }

    public function test_recovered_scene_image_is_not_regenerated_by_a_second_batch(): void
    {
        app(FakeProviderScenario::class)->failSafetyTimes(1, ProviderCapability::Image);

        $this->addCharacter('Robby the robot');
        $this->addScene(1, 'Robby the robot picks up a bloody knife in the workshop at night.');

        $this->post(route('storyboard.generate-images', [$this->project, $this->video]))->assertRedirect();

        $this->assertSame(3, ProviderCall::count());

        // Second batch: the recovered scene already has a ready image and is
        // never regenerated without an explicit regenerate flag.
        $this->post(route('storyboard.generate-images', [$this->project, $this->video]))->assertRedirect();

        $this->assertSame(3, ProviderCall::count());
        $this->assertSame(1, GenerationJob::query()->count());
    }
}
