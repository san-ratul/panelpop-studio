<?php

namespace Tests\Feature;

use App\Enums\ProviderCapability;
use App\Models\ElevenLabsVoice;
use App\Models\User;
use App\Services\Voices\ElevenLabsVoiceCatalog;
use Database\Factories\ProviderSettingsFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Voice library (AITUBER mission §10): provider-synced catalog with
 * search/filter, preview proxying restricted to the provider allowlist, and
 * authentication.
 */
class VoiceLibraryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->user = User::factory()->create();
    }

    private function seedVoices(): void
    {
        foreach ([
            ['voice_id' => 'v-alice', 'name' => 'Alice', 'gender' => 'female', 'category' => 'premade', 'use_case' => 'narration', 'preview_url' => 'https://storage.googleapis.com/eleven-public-cdn/a.mp3'],
            ['voice_id' => 'v-bob', 'name' => 'Bob', 'gender' => 'male', 'category' => 'premade', 'use_case' => 'characters', 'preview_url' => null],
            ['voice_id' => 'v-carol', 'name' => 'Carol', 'gender' => 'female', 'category' => 'cloned', 'use_case' => 'narration', 'preview_url' => 'https://evil.example.com/c.mp3'],
        ] as $voice) {
            ElevenLabsVoice::query()->create(array_merge($voice, ['synced_at' => now()]));
        }
    }

    public function test_index_requires_authentication(): void
    {
        $this->get('/voices')->assertRedirect(route('login'));
    }

    public function test_index_lists_the_cached_voices(): void
    {
        $this->seedVoices();

        $response = $this->actingAs($this->user)->get('/voices');

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->component('Voices/Index')
            ->has('voices.data', 3)
            ->where('totalVoices', 3)
            ->has('facetLanguages')
            ->has('facetGenders'));
    }

    public function test_search_and_filters_narrow_the_library(): void
    {
        $this->seedVoices();

        $this->actingAs($this->user)->get('/voices?q=ali')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('voices.data', 1));

        $this->actingAs($this->user)->get('/voices?gender=male')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('voices.data', 1));

        $this->actingAs($this->user)->get('/voices?category=cloned')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('voices.data', 1));
    }

    public function test_sync_without_a_configured_elevenlabs_provider_reports_actionably(): void
    {
        $response = $this->actingAs($this->user)->postJson('/voices/sync');

        $response->assertStatus(422);
        $response->assertJsonStructure(['message']);
    }

    public function test_sync_walks_account_voices_then_shared_library_pages_without_duplicates(): void
    {
        ProviderSettingsFactory::new()
            ->forCapability(ProviderCapability::Tts)
            ->asDefault()
            ->withCredentials('xl-test-key')
            ->create(['provider' => 'elevenlabs']);

        Http::fake([
            'api.elevenlabs.io/v1/voices*' => Http::response([
                'voices' => [
                    [
                        'voice_id' => 'account-1',
                        'name' => 'Roger - Account Voice',
                        'category' => 'premade',
                        'labels' => ['gender' => 'male', 'age' => 'middle_aged'],
                    ],
                ],
            ], 200),
            // Verified live provider contract (2026-11-02): numeric page
            // pagination, has_more flag, total_count.
            'api.elevenlabs.io/v1/shared-voices*' => Http::sequence()
                ->push([
                    'voices' => [
                        [
                            'voice_id' => 'shared-1',
                            'name' => 'Caro - Podcast',
                            'category' => 'professional',
                            'gender' => 'female',
                            'age' => 'young',
                            'accent' => 'american',
                            'use_case' => 'narrative_story',
                            'language' => 'en',
                            'free_users_allowed' => true,
                            'preview_url' => 'https://storage.googleapis.com/eleven-public-cdn/caro.mp3',
                        ],
                        [
                            'voice_id' => 'shared-2',
                            'name' => 'Premium Voice',
                            'category' => 'professional',
                            'gender' => 'male',
                            'language' => 'de',
                            'free_users_allowed' => false,
                            'preview_url' => 'https://attacker.invalid/x.mp3',
                        ],
                    ],
                    'has_more' => true,
                    'total_count' => 3,
                ], 200)
                ->push([
                    'voices' => [
                        [
                            'voice_id' => 'shared-3',
                            'name' => 'Last Page Voice',
                            'category' => 'generated',
                            'gender' => 'female',
                            'language' => 'es',
                            'preview_url' => 'https://storage.googleapis.com/eleven-public-cdn/last.mp3',
                        ],
                    ],
                    'has_more' => false,
                    'total_count' => 3,
                ], 200),
        ]);

        // Step 1: account voices + shared page 1.
        $response = $this->actingAs($this->user)->postJson('/voices/sync');

        $response->assertOk();
        $response->assertJsonFragment(['has_more' => true, 'provider_total' => 3]);
        $response->assertJsonFragment(['account_synced' => 1]);

        // Step 2: the next shared-library page.
        $response2 = $this->actingAs($this->user)->postJson('/voices/sync/page', ['page' => 2]);

        $response2->assertOk();
        $response2->assertJsonFragment(['has_more' => false, 'stored_voices' => 4]);

        $this->assertSame(4, ElevenLabsVoice::query()->count());

        $account = ElevenLabsVoice::query()->where('voice_id', 'account-1')->firstOrFail();
        $this->assertSame('account', $account->source);
        $this->assertSame('male', $account->gender);

        $caro = ElevenLabsVoice::query()->where('voice_id', 'shared-1')->firstOrFail();
        $this->assertSame('shared', $caro->source);
        $this->assertSame('female', $caro->gender);
        $this->assertSame('en', $caro->language);
        $this->assertSame('narrative_story', $caro->use_case);
        $this->assertNotNull($caro->preview_url);
        $this->assertTrue($caro->free_users_allowed);

        // Provider-flagged paid-tier voices are stored honestly; non-allowlisted
        // preview URLs are never stored for proxying.
        $premium = ElevenLabsVoice::query()->where('voice_id', 'shared-2')->firstOrFail();
        $this->assertFalse($premium->free_users_allowed);
        $this->assertNull($premium->preview_url);

        // Re-running the same pages must NEVER duplicate (upsert by voice_id).
        $this->actingAs($this->user)->postJson('/voices/sync');
        $this->actingAs($this->user)->postJson('/voices/sync/page', ['page' => 2]);

        $this->assertSame(4, ElevenLabsVoice::query()->count());
        $this->assertSame(4, ElevenLabsVoice::query()->distinct('voice_id')->count('voice_id'));
    }

    public function test_search_endpoint_serves_the_picker_as_json(): void
    {
        $this->seedVoices();

        $response = $this->actingAs($this->user)->getJson('/voices/search?q=ali');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [['id', 'voice_id', 'name', 'has_preview', 'free_users_allowed', 'source']],
            'current_page',
            'last_page',
            'total',
            'facets' => ['genders', 'categories', 'use_cases', 'languages'],
            'stored_voices',
        ]);
        $response->assertJsonFragment(['total' => 1]);

        // Filters + pagination bounds are enforced server-side.
        $this->actingAs($this->user)->getJson('/voices/search?gender=male')
            ->assertOk()
            ->assertJsonFragment(['total' => 1]);

        $this->actingAs($this->user)->getJson('/voices/search?per_page=500')
            ->assertStatus(422);
    }

    public function test_search_endpoint_requires_authentication(): void
    {
        $this->get('/voices/search')->assertRedirect(route('login'));
    }

    public function test_preview_requires_an_allowlisted_cached_url(): void
    {
        $this->seedVoices();

        $allowed = ElevenLabsVoice::query()->where('voice_id', 'v-alice')->firstOrFail();
        $evil = ElevenLabsVoice::query()->where('voice_id', 'v-carol')->firstOrFail();
        $noPreview = ElevenLabsVoice::query()->where('voice_id', 'v-bob')->firstOrFail();

        Http::fake([
            'storage.googleapis.com/*' => Http::response('fake-bytes', 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        $this->actingAs($this->user)->get("/voices/{$allowed->id}/preview")
            ->assertOk();

        $this->actingAs($this->user)->get("/voices/{$evil->id}/preview")
            ->assertNotFound();

        $this->actingAs($this->user)->get("/voices/{$noPreview->id}/preview")
            ->assertNotFound();

        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://storage.googleapis.com/'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'evil.example.com'));
    }

    public function test_preview_accepts_provider_audio_mislabeled_as_text_plain(): void
    {
        // Observed live (2026-11-02): the provider CDN serves the MP3
        // previews with Content-Type text/plain. The proxy must still serve
        // the real audio (detected by its magic bytes), labeled as audio.
        $mislabeled = ElevenLabsVoice::query()->create([
            'voice_id' => 'v-mislabeled',
            'name' => 'Mislabeled',
            'preview_url' => 'https://storage.googleapis.com/eleven-public-cdn/mislabeled.mp3',
            'synced_at' => now(),
        ]);

        $notAudio = ElevenLabsVoice::query()->create([
            'voice_id' => 'v-not-audio',
            'name' => 'Not audio',
            'preview_url' => 'https://storage.googleapis.com/eleven-public-cdn/broken.mp3',
            'synced_at' => now(),
        ]);

        Http::fake([
            'storage.googleapis.com/eleven-public-cdn/mislabeled.mp3' => Http::response('ID3'."\xFF\xFB\x90\x44", 200, ['Content-Type' => 'text/plain']),
            'storage.googleapis.com/eleven-public-cdn/broken.mp3' => Http::response('<html>error</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $response = $this->actingAs($this->user)->get("/voices/{$mislabeled->id}/preview");

        $response->assertOk();
        $this->assertSame('audio/mpeg', $response->headers->get('Content-Type'));

        // Non-audio payloads (no magic bytes, wrong type) stay rejected.
        $this->actingAs($this->user)->get("/voices/{$notAudio->id}/preview")
            ->assertStatus(502);
    }

    public function test_preview_url_allowlist_rules(): void
    {
        $this->assertTrue(ElevenLabsVoiceCatalog::isAllowedPreviewUrl('https://storage.googleapis.com/eleven-public-cdn/a.mp3'));
        $this->assertTrue(ElevenLabsVoiceCatalog::isAllowedPreviewUrl('https://api.elevenlabs.io/v1/voices/x/audio'));
        $this->assertTrue(ElevenLabsVoiceCatalog::isAllowedPreviewUrl('https://cdn.elevenlabs.io/a.mp3'));

        $this->assertFalse(ElevenLabsVoiceCatalog::isAllowedPreviewUrl('http://storage.googleapis.com/a.mp3'));
        $this->assertFalse(ElevenLabsVoiceCatalog::isAllowedPreviewUrl('https://evil.example.com/a.mp3'));
        $this->assertFalse(ElevenLabsVoiceCatalog::isAllowedPreviewUrl('https://storage.googleapis.com.evil.com/a.mp3'));
        $this->assertFalse(ElevenLabsVoiceCatalog::isAllowedPreviewUrl('https://user:pass@api.elevenlabs.io/a.mp3'));
        $this->assertFalse(ElevenLabsVoiceCatalog::isAllowedPreviewUrl('https://api.elevenlabs.io:8443/a.mp3'));
        $this->assertFalse(ElevenLabsVoiceCatalog::isAllowedPreviewUrl(null));
    }
}
