<?php

namespace Tests\Feature\Phase10;

use App\Enums\AssetStatus;
use App\Enums\AssetType;
use App\Enums\GenerationJobStatus;
use App\Enums\GenerationJobType;
use App\Enums\ProviderCapability;
use App\Models\Asset;
use App\Models\Character;
use App\Models\GenerationJob;
use App\Models\Project;
use App\Models\ProviderCall;
use App\Models\User;
use Database\Factories\ProviderSettingsFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as InertiaAssert;
use Tests\TestCase;

/**
 * Image-Generation-Studio acceptance (Part 5/6): provider capability
 * metadata drives the exposed controls, unsupported settings are rejected
 * server-side, generation runs through the ledger job and persists a
 * studio_image asset with full generation metadata, and the reuse actions
 * are ownership-enforced.
 */
class ImageStudioTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media-private');
        Storage::fake(config('ai.artifact_disk'));

        $this->user = User::factory()->create();
        $this->project = Project::factory()->for($this->user)->create();

        $this->actingAs($this->user);
    }

    private function fakeMossService(): void
    {
        Http::fake([
            '127.0.0.1:7901/generate' => Http::response([
                'file' => 'gen-1.png',
                'width' => 1024,
                'height' => 1024,
                'seed' => 42,
                'generation_seconds' => 2.5,
            ], 200),
            '127.0.0.1:7901/file/*' => Http::response(UploadedFile::fake()->createWithContent(
                'gen-1.png',
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='),
            )->getContent(), 200),
        ]);
    }

    public function test_owner_sees_the_studio_with_provider_capabilities(): void
    {
        $this->get(route('studio.show', $this->project))
            ->assertOk()
            ->assertInertia(fn (InertiaAssert $page) => $page
                ->component('ImageStudio/Index')
                ->where('providers.0.slug', 'moss')
                ->where('providers.0.capabilities.negative_prompt', true)
                ->where('providers.0.capabilities.steps', true)
                ->where('providers.0.capabilities.reference_image', false));
    }

    public function test_generation_persists_a_studio_image_with_metadata(): void
    {
        $this->fakeMossService();

        $this->post(route('studio.generate', $this->project), [
            'provider' => 'moss',
            'prompt' => 'A cheerful cartoon robot mascot',
            'negative_prompt' => 'text, watermark',
            'width' => 1024,
            'height' => 1024,
            'steps' => 20,
            'guidance' => 3.0,
            'seed' => 42,
            'num_images' => 1,
            'save_prompt' => true,
            'label' => 'Robot mascot',
        ])->assertRedirect();

        $job = GenerationJob::query()->sole();

        $this->assertSame(GenerationJobType::ImageStudio, $job->type);
        $this->assertSame(GenerationJobStatus::Succeeded, $job->status);

        $asset = Asset::query()->sole();

        $this->assertSame(AssetType::StudioImage, $asset->type);
        $this->assertSame(AssetStatus::Ready, $asset->status);
        $this->assertSame('A cheerful cartoon robot mascot', $asset->meta['prompt']);
        $this->assertSame('text, watermark', $asset->meta['negative_prompt']);
        $this->assertSame(42, $asset->meta['seed']);
        $this->assertSame('moss', $asset->meta['provider']);

        // Prompt library entry saved.
        $this->assertDatabaseHas('image_prompts', [
            'project_id' => $this->project->id,
            'label' => 'Robot mascot',
        ]);

        // Local generation is free: zero USD provider cost recorded.
        $this->assertSame(0.0, (float) ProviderCall::query()->sum('cost_actual'));
    }

    public function test_unsupported_settings_for_the_provider_are_rejected(): void
    {
        // The OpenAI image provider has no negative prompt/steps/guidance.
        ProviderSettingsFactory::new()
            ->forCapability(ProviderCapability::Image)
            ->asDefault()
            ->withProvider('openai')
            ->withCredentials('test-credential-1234')
            ->create();

        $this->post(route('studio.generate', $this->project), [
            'provider' => 'openai',
            'prompt' => 'A cheerful cartoon robot mascot',
            'negative_prompt' => 'text, watermark',
            'width' => 1024,
            'height' => 1024,
        ])->assertRedirect()->assertSessionHas('warning');

        $this->assertSame(0, GenerationJob::query()->count());
    }

    public function test_only_one_studio_generation_runs_at_a_time(): void
    {
        $this->fakeMossService();

        $this->post(route('studio.generate', $this->project), [
            'provider' => 'moss',
            'prompt' => 'First generation',
            'width' => 1024,
            'height' => 1024,
        ])->assertRedirect();

        // A running job blocks a second launch.
        GenerationJob::query()->update(['status' => GenerationJobStatus::Running]);

        $this->post(route('studio.generate', $this->project), [
            'provider' => 'moss',
            'prompt' => 'Second generation',
            'width' => 1024,
            'height' => 1024,
        ])->assertRedirect()->assertSessionHas('warning');
    }

    public function test_a_studio_image_can_become_a_character_reference(): void
    {
        $this->fakeMossService();

        $this->post(route('studio.generate', $this->project), [
            'provider' => 'moss',
            'prompt' => 'Character sheet',
            'width' => 1024,
            'height' => 1024,
        ])->assertRedirect();

        $asset = Asset::query()->sole();
        $character = Character::factory()->for($this->project)->create();

        $this->post(route('studio.assets.use-as-reference', [$this->project, $asset]), [
            'character_id' => $character->id,
        ])->assertRedirect();

        $this->assertSame($asset->id, $character->fresh()->reference_asset_id);
    }

    public function test_another_user_cannot_touch_the_studio(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other);

        $this->get(route('studio.show', $this->project))->assertForbidden();

        $this->actingAs($this->user);

        $asset = Asset::factory()->for($this->project)->create([
            'type' => AssetType::StudioImage,
            'disk' => 'media-private',
            'path' => 'studio/test.png',
            'mime' => 'image/png',
        ]);

        $this->actingAs($other);

        $this->delete(route('studio.assets.destroy', [$this->project, $asset]))->assertForbidden();
    }
}
