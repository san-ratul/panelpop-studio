<?php

namespace Tests\Feature\Phase10;

use App\Enums\ProviderCapability;
use App\Models\Project;
use App\Models\User;
use App\Models\VoiceProfile;
use App\Models\VoiceSample;
use Database\Factories\ProviderSettingsFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as InertiaAssert;
use Tests\TestCase;

/**
 * Voice Studio acceptance (Part 8): sample upload validation, the consent
 * requirement for cloned voices, user-owned library management, and the
 * honest capability metadata per TTS provider.
 */
class VoiceStudioTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media-private');

        $this->user = User::factory()->create();
        $this->project = Project::factory()->for($this->user)->create();

        $this->actingAs($this->user);
    }

    public function test_the_page_reports_provider_capabilities_honestly(): void
    {
        $this->get(route('voice-studio.index'))
            ->assertOk()
            ->assertInertia(fn (InertiaAssert $page) => $page
                ->component('VoiceStudio/Index')
                ->where('capabilities.supports_custom_voices', false)
                ->has('profiles', 0));
    }

    public function test_a_voice_sample_upload_is_validated_and_stored_privately(): void
    {
        $wav = $this->minimalWav();

        $this->post(route('voice-studio.samples.store'), [
            'sample' => UploadedFile::fake()->createWithContent('voice.wav', $wav),
        ], ['Accept' => 'application/json'])->assertRedirect();

        $sample = VoiceSample::query()->sole();

        $this->assertSame($this->user->id, $sample->user_id);
        $this->assertSame('media-private', $sample->disk);
        Storage::disk('media-private')->assertExists($sample->path);
        $this->assertGreaterThan(0, (int) $sample->size_bytes);
    }

    public function test_disallowed_sample_formats_are_rejected(): void
    {
        $this->post(route('voice-studio.samples.store'), [
            'sample' => UploadedFile::fake()->createWithContent('not-audio.txt', 'plain text'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('sample');

        $this->assertSame(0, VoiceSample::query()->count());
    }

    public function test_cloned_voice_requires_consent_and_a_sample(): void
    {
        $this->from(route('voice-studio.index'));

        // No consent → rejected.
        $this->post(route('voice-studio.profiles.store'), [
            'name' => 'My clone',
            'kind' => 'cloned',
            'voice_sample_id' => null,
        ])->assertSessionHasErrors('consent');

        $this->assertSame(0, VoiceProfile::query()->count());
    }

    public function test_a_cloned_voice_is_created_with_consent_metadata(): void
    {
        // Local VoxCPM2 configured as the TTS provider (cloning capable).
        ProviderSettingsFactory::new()
            ->forCapability(ProviderCapability::Tts)
            ->asDefault()
            ->withProvider('voxcpm2')
            ->create();

        $wav = $this->minimalWav();

        $this->post(route('voice-studio.samples.store'), [
            'sample' => UploadedFile::fake()->createWithContent('voice.wav', $wav),
        ])->assertRedirect();

        $sample = VoiceSample::query()->sole();

        $this->post(route('voice-studio.profiles.store'), [
            'name' => 'Marco (cloned)',
            'description' => 'Narrator voice for the series',
            'kind' => 'cloned',
            'voice_sample_id' => $sample->id,
            'reference_text' => 'Hello there, my name is Marco, and I love telling stories.',
            'language' => 'en',
            'gender' => 'male',
            'consent' => true,
        ])->assertRedirect();

        $profile = VoiceProfile::query()->sole();

        $this->assertSame('cloned', $profile->kind);
        $this->assertSame($sample->id, $profile->voice_sample_id);
        $this->assertNotNull($profile->consent_confirmed_at);
        $this->assertStringContainsString('permission', (string) $profile->consent_statement);
    }

    public function test_voice_ownership_is_enforced(): void
    {
        $sample = VoiceSample::query()->create([
            'user_id' => $this->user->id,
            'disk' => 'media-private',
            'path' => 'voice-samples/test.wav',
            'mime' => 'audio/wav',
            'size_bytes' => 100,
        ]);

        $profile = VoiceProfile::query()->create([
            'user_id' => $this->user->id,
            'name' => 'Private voice',
            'kind' => 'cloned',
            'provider' => 'voxcpm2',
            'voice_sample_id' => $sample->id,
            'consent_confirmed_at' => now(),
            'consent_statement' => 'test',
        ]);

        $other = User::factory()->create();
        $this->actingAs($other);

        $this->patch(route('voice-studio.profiles.update', $profile), ['name' => 'Hacked'])
            ->assertForbidden();

        $this->delete(route('voice-studio.profiles.destroy', $profile))
            ->assertForbidden();

        $this->delete(route('voice-studio.samples.destroy', $sample))
            ->assertForbidden();

        $this->get(route('voice-studio.profiles.preview', $profile))->assertForbidden();
    }

    public function test_a_sample_in_use_cannot_be_deleted(): void
    {
        $sample = VoiceSample::query()->create([
            'user_id' => $this->user->id,
            'disk' => 'media-private',
            'path' => 'voice-samples/in-use.wav',
            'mime' => 'audio/wav',
            'size_bytes' => 100,
        ]);

        VoiceProfile::query()->create([
            'user_id' => $this->user->id,
            'name' => 'In use',
            'kind' => 'cloned',
            'provider' => 'voxcpm2',
            'voice_sample_id' => $sample->id,
            'consent_confirmed_at' => now(),
            'consent_statement' => 'test',
        ]);

        $this->delete(route('voice-studio.samples.destroy', $sample))
            ->assertRedirect()
            ->assertSessionHas('warning');

        $this->assertSame(1, VoiceSample::query()->count());
    }

    /**
     * A minimal valid RIFF/WAVE file (44-byte header + 1 sample).
     */
    private function minimalWav(): string
    {
        $header = 'RIFF'.pack('N', 36).'WAVE';
        $fmt = 'fmt '.pack('N', 16).pack('v', 1).pack('v', 1).pack('N', 24000).pack('N', 48000).pack('v', 2).pack('v', 16);
        $data = 'data'.pack('N', 2)."\x00\x00";

        return $header.$fmt.$data;
    }
}
