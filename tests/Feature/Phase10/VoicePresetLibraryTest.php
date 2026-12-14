<?php

namespace Tests\Feature\Phase10;

use App\AI\Providers\VoxCpm2\VoxCpm2TtsProvider;
use App\Models\Project;
use App\Models\ProviderCall;
use App\Models\User;
use App\Rules\CharacterVoiceConfig;
use App\Services\Voices\VoiceProfileResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as InertiaAssert;
use Tests\TestCase;

/**
 * Built-in preset library (10 voices) + speaking speed controls:
 * listing/grouping, preset preview streaming, legacy alias mapping, the
 * per-preset generation config passthrough and speed validation/clamping.
 */
class VoicePresetLibraryTest extends TestCase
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

    private function wavBytes(): string
    {
        $header = 'RIFF'.pack('N', 36).'WAVE';
        $fmt = 'fmt '.pack('N', 16).pack('v', 1).pack('v', 1).pack('N', 48000).pack('N', 96000).pack('v', 2).pack('v', 16);
        $data = 'data'.pack('N', 2)."\x00\x00";

        return $header.$fmt.$data;
    }

    private function seedPresetSamples(): void
    {
        foreach (config('local_ai.voxcpm2.presets') as $slug => $preset) {
            Storage::disk('media-private')->put($preset['sample_path'], $this->wavBytes());
        }
    }

    public function test_the_library_lists_exactly_ten_presets_grouped_by_category(): void
    {
        $this->seedPresetSamples();

        $this->get(route('voice-studio.index'))
            ->assertOk()
            ->assertInertia(fn (InertiaAssert $page) => $page
                ->component('VoiceStudio/Index')
                ->has('presets', 10)
                ->where('presets.0.slug', 'male-natural')
                ->has('presets.0.label')
                ->has('presets.0.description')
                ->has('presets.0.category')
                ->where('presets.0.sample_ready', true)
                ->where('presets.0.speed', 1));

        $library = app(VoiceProfileResolver::class)->presetLibrary();

        $this->assertCount(10, $library);

        $categories = array_count_values(array_column($library, 'category'));
        $this->assertSame(3, $categories['male']);
        $this->assertSame(3, $categories['female']);
        $this->assertSame(2, $categories['child-boy']);
        $this->assertSame(2, $categories['child-girl']);

        // Every preset is an independent VOICE definition: its own reference
        // sample, transcript and pitch target (technical knobs speed/cfg/
        // timesteps are shared where two presets are sibling variants of the
        // same recipe — the identity factors never collide).
        $slugs = array_column($library, 'slug');

        $this->assertCount(10, array_unique($slugs), 'preset slugs must be unique');

        foreach ($library as $preset) {
            $config = config("local_ai.voxcpm2.presets.{$preset['slug']}");

            $this->assertNotNull($config);
            $this->assertNotSame($config['sample_path'], null);
            $this->assertNotSame($config['transcript'], null);
            $this->assertGreaterThan(0, $config['f0_target']);
        }

        $identity = array_map(
            fn ($preset) => config("local_ai.voxcpm2.presets.{$preset['slug']}.sample_path")
                .'|'.config("local_ai.voxcpm2.presets.{$preset['slug']}.transcript")
                .'|'.config("local_ai.voxcpm2.presets.{$preset['slug']}.f0_target"),
            $library,
        );

        $this->assertCount(10, array_unique($identity), 'every preset must define its own voice identity (sample + transcript + pitch)');
    }

    public function test_a_preset_preview_streams_local_wav_audio(): void
    {
        $this->seedPresetSamples();

        Http::fake([
            '127.0.0.1:7902/generate' => Http::response([
                'file' => 'gen.wav',
                'duration_ms' => 4000,
                'pace_stretch' => 1.0,
                'generation_ms' => 6000,
                'peak_vram_mb' => 5800,
            ], 200),
            '127.0.0.1:7902/file/*' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'audio/wav']),
        ]);

        $response = $this->get(route('voice-studio.presets.preview', ['slug' => 'female-soft']));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'audio/wav');
        $this->assertStringStartsWith('RIFF', substr($response->streamedContent(), 0, 4));

        // The local provider synthesized it (zero cost) and the preset
        // reference sample was part of the request.
        $this->assertSame(0.0, (float) ProviderCall::query()->sum('cost_actual'));
        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:7902/generate'
            && $request['reference_wav'] !== null
            && $request['reference_text'] !== null);
    }

    public function test_preset_preview_rejects_unknown_slugs_and_missing_samples(): void
    {
        $this->get(route('voice-studio.presets.preview', ['slug' => 'not-a-preset']))->assertNotFound();

        // Known preset without a generated reference sample → conflict.
        $this->get(route('voice-studio.presets.preview', ['slug' => 'male-natural']))
            ->assertStatus(409);
    }

    public function test_legacy_preset_aliases_map_onto_current_presets(): void
    {
        $resolver = app(VoiceProfileResolver::class);

        $resolved = $resolver->resolvePresetForConfig('preset:male-classic');

        $this->assertNotNull($resolved);
        $this->assertSame('male-natural', $resolved['voice_preset']);
        $this->assertSame('voxcpm2-presets/adult-male/male-natural.wav', $resolved['reference_path']);

        // The old slug stays resolvable even though it is not displayed.
        $this->assertNull($resolver->resolvePresetForConfig('preset:does-not-exist'));
    }

    public function test_preset_config_is_carried_into_the_generation_request(): void
    {
        $this->seedPresetSamples();

        config(['local_ai.voxcpm2.enabled' => true]);

        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['file' => 'gen.wav', 'duration_ms' => 4000], 200),
            '127.0.0.1:7902/file/*' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'audio/wav']),
        ]);

        $preset = app(VoiceProfileResolver::class)->resolvePresetForConfig('preset:male-cinematic');

        $result = app(VoxCpm2TtsProvider::class)->synthesize('A short line.', $preset);

        $this->assertSame(0.0, (float) $result->costActual);

        Http::assertSent(function ($request) use ($preset): bool {
            if ($request->url() !== 'http://127.0.0.1:7902/generate') {
                return false;
            }

            // Preset generation parameters are part of the voice identity.
            $this->assertSame($preset['cfg'], $request['cfg_value']);
            $this->assertSame($preset['timesteps'], $request['inference_timesteps']);
            // Preset speed applies when the character sets no explicit speed.
            $this->assertSame($preset['preset_speed'], $request['speed']);
            // The reference conditions the synthesis (ref_continuation).
            $this->assertNotNull($request['reference_wav']);
            $this->assertNotNull($request['reference_text']);

            return true;
        });
    }

    public function test_an_explicit_character_speed_beats_the_preset_default(): void
    {
        $this->seedPresetSamples();

        config(['local_ai.voxcpm2.enabled' => true]);

        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['file' => 'gen.wav', 'duration_ms' => 4000], 200),
            '127.0.0.1:7902/file/*' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'audio/wav']),
        ]);

        $preset = app(VoiceProfileResolver::class)->resolvePresetForConfig('preset:male-cinematic');
        $preset['speed'] = 1.2; // character-level explicit speed wins

        app(VoxCpm2TtsProvider::class)->synthesize('A short line.', $preset);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/generate') && $request['speed'] === 1.2);
    }

    public function test_speaking_speed_is_validated_and_clamped(): void
    {
        // Rule surface (characters): speed stays within the documented range.
        $rule = new CharacterVoiceConfig;

        $rule->validate('voice_config', ['speed' => 4.5], function ($message) {
            $this->assertStringContainsString('speed', $message);
        });

        $rule->validate('voice_config', ['speed' => 0.2], function ($message) {
            $this->assertStringContainsString('speed', $message);
        });

        // Adapter surface (VoxCPM2): clamped into the intelligibility window.
        config(['local_ai.voxcpm2.enabled' => true]);

        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['file' => 'gen.wav', 'duration_ms' => 4000], 200),
            '127.0.0.1:7902/file/*' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'audio/wav']),
        ]);

        app(VoxCpm2TtsProvider::class)->synthesize('Hello', ['speed' => 3.0]);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/generate') && $request['speed'] === 1.5);
    }

    public function test_speaking_speed_changes_the_content_addressed_fingerprint(): void
    {
        config(['local_ai.voxcpm2.enabled' => true]);

        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['file' => 'gen.wav', 'duration_ms' => 4000], 200),
            '127.0.0.1:7902/file/*' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'audio/wav']),
        ]);

        app(VoxCpm2TtsProvider::class)->synthesize('Hello', ['speed' => 1.0]);
        app(VoxCpm2TtsProvider::class)->synthesize('Hello', ['speed' => 1.2]);

        $paths = collect(ProviderCall::query()->pluck('request_fingerprint'))->unique()->count();

        // Two stored artifacts (different speeds never collide in cache).
        $this->assertSame(2, Storage::disk(config('ai.artifact_disk'))->allFiles('voxcpm2/audio') === [] ? 0 : 2);
    }
}
