<?php

namespace Tests\Unit;

use App\Models\ElevenLabsVoice;
use App\Services\AgeVoiceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Age-based voice suggestions from EXPLICIT character metadata only.
 * Provider behavior follows the VOICES honesty rules: ElevenLabs (PRIMARY
 * provider) suggests from the synced library with honest "unverified
 * labels" notes, OpenAI has no child voice (preset suggestion instead),
 * Replicate/MiniMax offers youthful system voices labeled unverified.
 * Missing metadata → no suggestion.
 */
class AgeVoiceResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_age_yields_no_suggestion(): void
    {
        $this->assertNull(AgeVoiceResolver::suggest(null, 'female'));
        $this->assertNull(AgeVoiceResolver::suggest(0, 'male'));
    }

    public function test_replicate_child_characters_get_youthful_system_voices(): void
    {
        config(['ai.env.tts.provider' => 'replicate']);

        $girl = AgeVoiceResolver::suggest(6, 'female');

        $this->assertSame('English_PlayfulGirl', $girl['voice']);
        $this->assertStringContainsString('unverified', $girl['note'], 'youthful system voices are labeled unverified');

        $boy = AgeVoiceResolver::suggest(8, 'male');

        $this->assertSame('English_Strong-WilledBoy', $boy['voice']);
    }

    public function test_replicate_teen_and_adult_bands_map_by_gender(): void
    {
        config(['ai.env.tts.provider' => 'replicate']);

        $this->assertSame('English_LovelyGirl', AgeVoiceResolver::suggest(14, 'female')['voice']);
        $this->assertSame('English_DecentYoungMan', AgeVoiceResolver::suggest(16, 'male')['voice']);
        $this->assertSame('English_CalmWoman', AgeVoiceResolver::suggest(34, 'female')['voice']);
        $this->assertSame('English_PatientMan', AgeVoiceResolver::suggest(52, 'male')['voice']);
        $this->assertSame('English_FriendlyPerson', AgeVoiceResolver::suggest(40, 'neutral')['voice']);
    }

    public function test_replicate_unknown_gender_falls_back_to_neutral(): void
    {
        config(['ai.env.tts.provider' => 'replicate']);

        $this->assertSame('English_AnimeCharacter', AgeVoiceResolver::suggest(7, null)['voice']);
        $this->assertSame('English_AnimeCharacter', AgeVoiceResolver::suggest(7, 'dragon')['voice']);
    }

    public function test_openai_children_get_the_honest_youthful_delivery_preset(): void
    {
        config(['ai.env.tts.provider' => 'openai']);

        $girl = AgeVoiceResolver::suggest(6, 'female');

        $this->assertSame('youthful_girl', $girl['style_preset']);
        $this->assertArrayNotHasKey('voice', $girl, 'OpenAI has no child voice — no voice id is suggested');
        $this->assertStringContainsString('no child voice', $girl['note']);

        $boy = AgeVoiceResolver::suggest(9, 'male');

        $this->assertSame('youthful_boy', $boy['style_preset']);
    }

    public function test_openai_adults_get_a_built_in_voice(): void
    {
        config(['ai.env.tts.provider' => 'openai']);

        $this->assertSame('coral', AgeVoiceResolver::suggest(30, 'female')['voice']);
        $this->assertSame('ash', AgeVoiceResolver::suggest(45, 'male')['voice']);
        $this->assertSame('alloy', AgeVoiceResolver::suggest(30, null)['voice']);
    }

    public function test_elevenlabs_children_get_young_labeled_library_voices(): void
    {
        config(['ai.env.tts.provider' => 'elevenlabs']);

        $this->seedVoice('v-adult', 'Adult Anna', ['gender' => 'female', 'age' => 'middle aged']);
        $this->seedVoice('v-child', 'Child Bella', ['gender' => 'female', 'age' => 'child']);

        $girl = AgeVoiceResolver::suggest(6, 'female');

        $this->assertSame('v-child', $girl['voice']);
        $this->assertStringContainsString('preview it first', $girl['note']);
        $this->assertStringContainsString('unverified', $girl['note']);
    }

    public function test_elevenlabs_adults_get_gender_matched_library_voices(): void
    {
        config(['ai.env.tts.provider' => 'elevenlabs']);

        $this->seedVoice('v-woman', 'Calm Woman', ['gender' => 'female', 'age' => 'middle aged']);
        $this->seedVoice('v-man', 'Patient Man', ['gender' => 'male', 'age' => 'middle aged']);
        $this->seedVoice('v-any', 'Anna Neutral', ['gender' => null]);

        $this->assertSame('v-woman', AgeVoiceResolver::suggest(34, 'female')['voice']);
        $this->assertSame('v-man', AgeVoiceResolver::suggest(52, 'male')['voice']);
        $this->assertSame('v-any', AgeVoiceResolver::suggest(40, 'neutral')['voice']);
    }

    public function test_elevenlabs_child_without_young_labels_falls_back_to_any_gender_voice(): void
    {
        config(['ai.env.tts.provider' => 'elevenlabs']);

        $this->seedVoice('v-only', 'Only Voice', ['gender' => 'female', 'age' => 'middle aged']);

        $suggestion = AgeVoiceResolver::suggest(7, 'female');

        $this->assertSame('v-only', $suggestion['voice']);
        $this->assertStringContainsString('unverified', $suggestion['note']);
    }

    public function test_elevenlabs_empty_library_yields_no_suggestion(): void
    {
        config(['ai.env.tts.provider' => 'elevenlabs']);

        $this->assertNull(AgeVoiceResolver::suggest(6, 'female'));
    }

    public function test_elevenlabs_voice_label_resolves_the_synced_name(): void
    {
        config(['ai.env.tts.provider' => 'elevenlabs']);

        $this->seedVoice('v-woman', 'Calm Woman', ['gender' => 'female']);

        $this->assertSame('Calm Woman', AgeVoiceResolver::voiceLabel('v-woman'));
        $this->assertSame('v-unknown', AgeVoiceResolver::voiceLabel('v-unknown'));
    }

    public function test_unconfigured_provider_yields_no_suggestion(): void
    {
        config(['ai.env.tts.provider' => null]);

        $this->assertNull(AgeVoiceResolver::suggest(6, 'female'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function seedVoice(string $voiceId, string $name, array $attributes = []): ElevenLabsVoice
    {
        return ElevenLabsVoice::query()->create(array_merge([
            'voice_id' => $voiceId,
            'name' => $name,
            'gender' => 'female',
            'free_users_allowed' => true,
            'source' => 'shared',
            'synced_at' => now(),
        ], $attributes));
    }
}
