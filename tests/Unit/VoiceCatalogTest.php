<?php

namespace Tests\Unit;

use App\AI\Support\VoiceCatalog;
use App\Models\ElevenLabsVoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VoiceCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_voice_groups_cover_every_configured_voice_exactly_once(): void
    {
        config(['ai.env.tts.provider' => 'openai']);

        $configured = array_values((array) config('ai.openai.tts.voices', []));

        $flattened = [];
        $labels = [];

        foreach (VoiceCatalog::voiceGroups() as $group) {
            $this->assertNotSame('', $group['label']);

            foreach ($group['options'] as $option) {
                $flattened[] = $option['value'];
                $labels[] = $option['label'];
            }
        }

        // Grouping reorders the configured voices (female/male/neutral), so
        // compare as sorted sets: same voices, each exactly once.
        sort($configured);
        sort($flattened);

        $this->assertSame($configured, $flattened);

        foreach ($labels as $label) {
            $this->assertNotSame('', $label);
        }
    }

    public function test_configured_voices_are_grouped_by_gender(): void
    {
        config(['ai.env.tts.provider' => 'openai']);

        $groups = VoiceCatalog::voiceGroups();
        $labels = array_column($groups, 'label');

        $this->assertContains('Female voices', $labels);
        $this->assertContains('Male voices', $labels);

        $female = $groups[array_search('Female voices', $labels, true)];
        $femaleVoices = array_column($female['options'], 'value');

        $this->assertContains('coral', $femaleVoices);
        $this->assertNotContains('onyx', $femaleVoices);
    }

    public function test_explicit_provider_overrides_the_env_provider(): void
    {
        config(['ai.env.tts.provider' => 'openai']);

        $this->assertSame([], VoiceCatalog::voiceGroups('elevenlabs'));
        $this->assertSame((string) config('ai.elevenlabs.default_voice'), VoiceCatalog::defaultVoice('elevenlabs'));
    }

    public function test_elevenlabs_provider_offers_the_synced_library_grouped_by_gender(): void
    {
        config(['ai.env.tts.provider' => 'elevenlabs']);

        $this->seedLibraryVoice('v-female', 'Aria', ['gender' => 'female', 'accent' => 'american', 'use_case' => 'narration']);
        $this->seedLibraryVoice('v-male', 'Brian', ['gender' => 'male', 'accent' => 'british']);
        $this->seedLibraryVoice('v-neutral', 'Delta', ['gender' => null]);

        $groups = VoiceCatalog::voiceGroups();
        $labels = array_column($groups, 'label');

        $this->assertContains('Female voices', $labels);
        $this->assertContains('Male voices', $labels);
        $this->assertContains('Other voices', $labels);

        $female = $groups[array_search('Female voices', $labels, true)];

        $this->assertSame('v-female', $female['options'][0]['value']);
        $this->assertSame('Aria — american — narration', $female['options'][0]['label']);

        $male = $groups[array_search('Male voices', $labels, true)];

        $this->assertSame('v-male', $male['options'][0]['value']);
    }

    public function test_elevenlabs_list_prefers_account_voices_and_flags_paid_tier(): void
    {
        config(['ai.env.tts.provider' => 'elevenlabs']);

        $sharedPaid = $this->seedLibraryVoice('v-paid', 'Zora', ['gender' => 'female', 'free_users_allowed' => false, 'source' => 'shared']);
        $sharedFree = $this->seedLibraryVoice('v-free', 'Milo', ['gender' => 'male', 'free_users_allowed' => true, 'source' => 'shared']);
        $account = $this->seedLibraryVoice('v-account', 'Alba', ['gender' => 'female', 'source' => 'account']);

        $options = [];
        $paidFlags = [];

        foreach (VoiceCatalog::voiceGroups() as $group) {
            foreach ($group['options'] as $option) {
                $options[] = $option['value'];
                $paidFlags[$option['value']] = str_contains($option['label'], '(Paid tier)');
            }
        }

        // Account voices first regardless of name ordering; the shared
        // non-free voice carries the honest "(Paid tier)" marker.
        $this->assertSame('v-account', $options[0]);
        $this->assertSame('v-paid', $options[1]);
        $this->assertSame('v-free', $options[2]);
        $this->assertFalse($paidFlags[$account->voice_id]);
        $this->assertTrue($paidFlags[$sharedPaid->voice_id]);
        $this->assertFalse($paidFlags[$sharedFree->voice_id]);
    }

    public function test_elevenlabs_empty_library_offers_no_groups(): void
    {
        config(['ai.env.tts.provider' => 'elevenlabs']);

        $this->assertSame([], VoiceCatalog::voiceGroups());
    }

    public function test_elevenlabs_default_voice_comes_from_the_provider_config(): void
    {
        config([
            'ai.env.tts.provider' => 'elevenlabs',
            'ai.elevenlabs.default_voice' => 'JBFqnCBsd6RMkjVDRZzb',
        ]);

        $this->assertSame('JBFqnCBsd6RMkjVDRZzb', VoiceCatalog::defaultVoice());
    }

    public function test_unknown_provider_offers_no_fabricated_voices(): void
    {
        config(['ai.env.tts.provider' => 'fake']);

        $this->assertSame([], VoiceCatalog::voiceGroups());
        $this->assertSame('', VoiceCatalog::defaultVoice());
    }

    public function test_style_presets_include_kids_singing_happy_and_sad(): void
    {
        $presets = VoiceCatalog::stylePresets();
        $values = array_column($presets, 'value');

        foreach (['natural', 'youthful_girl', 'youthful_boy', 'singing', 'happy', 'sad'] as $expected) {
            $this->assertContains($expected, $values);
        }

        foreach ($presets as $preset) {
            $this->assertNotSame('', $preset['label']);
            $this->assertLessThanOrEqual(4096, mb_strlen($preset['instructions']));
        }

        $natural = $presets[array_search('natural', $values, true)];

        $this->assertSame('', $natural['instructions']);

        foreach (['youthful_girl', 'youthful_boy', 'singing', 'happy', 'sad'] as $styled) {
            $preset = $presets[array_search($styled, $values, true)];

            $this->assertNotSame('', $preset['instructions']);
        }
    }

    public function test_preset_for_resolves_saved_instructions(): void
    {
        $this->assertSame('natural', VoiceCatalog::presetFor(null));
        $this->assertSame('natural', VoiceCatalog::presetFor('  '));

        $singing = VoiceCatalog::stylePresets()[array_search('singing', array_column(VoiceCatalog::stylePresets(), 'value'), true)];

        $this->assertSame('singing', VoiceCatalog::presetFor($singing['instructions']));
        $this->assertSame('custom', VoiceCatalog::presetFor('A very specific impression of a grumpy cat.'));
    }

    /**
     * Seeds one cached library voice row (provider API is the source of
     * truth; the table is only a refreshable cache).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function seedLibraryVoice(string $voiceId, string $name, array $attributes = []): ElevenLabsVoice
    {
        return ElevenLabsVoice::query()->create(array_merge([
            'voice_id' => $voiceId,
            'name' => $name,
            'gender' => 'female',
            'accent' => null,
            'use_case' => null,
            'free_users_allowed' => true,
            'source' => 'shared',
            'synced_at' => now(),
        ], $attributes));
    }
}
