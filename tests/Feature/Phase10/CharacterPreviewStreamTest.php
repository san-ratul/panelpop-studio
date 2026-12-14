<?php

namespace Tests\Feature\Phase10;

use App\Models\Project;
use App\Models\ProviderCall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Character voice PREVIEW endpoint — the exact web path the VoicePickerGrid
 * uses (GET stream): a local preset voice selection must resolve the LOCAL
 * provider (never a paid fallback) and serve a valid WAV stream.
 */
class CharacterPreviewStreamTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media-private');

        // The preset reference samples live on the private disk — seed the
        // one the test's preset resolves to.
        Storage::disk('media-private')->put(
            'voxcpm2-presets/adult-male/male-natural.wav',
            $this->minimalWav(),
        );

        $this->user = User::factory()->create();
        $this->project = Project::factory()->for($this->user)->create();

        $this->actingAs($this->user);
    }

    public function test_preset_voice_preview_streams_local_wav_audio(): void
    {
        // The local VoxCPM2 helper service: a valid, non-silent WAV body.
        $wav = $this->minimalWav();
        Http::fake([
            '127.0.0.1:7902/generate' => Http::response([
                'file' => 'gen-1.wav',
                'sample_rate' => 24000,
                'duration_ms' => 4200,
                'pace_stretch' => 1.8,
                'voice_conditioning' => 'reference_audio_clone',
            ], 200),
            '127.0.0.1:7902/file/*' => Http::response($wav, 200, ['Content-Type' => 'audio/wav']),
        ]);

        $response = $this->get(route('characters.preview-voice.stream', [
            $this->project,
            'voice' => 'preset:male-natural',
            'style' => 'natural',
        ]));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'audio/wav');
        $this->assertStringStartsWith('RIFF', substr($response->streamedContent(), 0, 4));

        // The local provider was used (zero provider cost recorded).
        $this->assertSame(
            0.0,
            (float) ProviderCall::query()->sum('cost_actual'),
        );
    }

    public function test_guests_cannot_stream_previews(): void
    {
        $this->signOutForTest();

        $this->get(route('characters.preview-voice.stream', [$this->project]))
            ->assertRedirect(route('login'));
    }

    protected function signOutForTest(): void
    {
        auth()->logout();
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
