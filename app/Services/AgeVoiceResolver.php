<?php

namespace App\Services;

use App\AI\Support\VoiceCatalog;
use App\Models\ElevenLabsVoice;

/**
 * Age-based voice resolution from EXPLICIT character metadata (age_years +
 * gender) — never inferred from names or appearance (VOICES honesty rules).
 *
 * Returns a suggestion, never an override: the suggested voice/preset is a
 * starting point the user confirms on the character page (and can preview).
 *
 * Provider behavior:
 * - voxcpm2 (LOCAL provider): suggests one of the ten built-in preset
 *   voices (config/local_ai.php) matched by age band + gender. The child
 *   presets are synthesized CHILDLIKE CHARACTER VOICES (tuned reference
 *   conditioning — no real child voice) and the note says to preview the
 *   voice before relying on it.
 * - elevenlabs (PRIMARY provider): suggests a voice from the SYNCED provider
 *   library matched by gender + age labels (child/teen bands prefer young
 *   age labels). Provider labels are unverified — the note tells the user
 *   to preview before relying on the suggestion. Empty library → no
 *   suggestion.
 * - replicate (minimax/speech-02-turbo): suggests a system voice_id per age
 *   band + gender. These voices are youthful-LEANING system voices whose
 *   actual child-likeness must be verified with real samples before the
 *   product may call them child voices; the UI labels stay honest.
 * - openai: OpenAI ships NO child voice (verified). For children the
 *   suggestion is the existing youthful-DELIVERY instruction preset applied
 *   on an adult voice ("Youthful girl/boy — childlike delivery (adult
 *   voice)"), represented by the preset key so the UI can fill the
 *   instructions field; for adults a built-in voice id is suggested.
 * - anything else / missing metadata: no suggestion.
 *
 * @return array{voice?: string, style_preset?: string, note: string}|null
 */
final class AgeVoiceResolver
{
    public static function suggest(?int $ageYears, ?string $gender): ?array
    {
        if ($ageYears === null || $ageYears < 1) {
            return null;
        }

        $band = self::band($ageYears);
        $gender = in_array($gender, ['female', 'male', 'neutral'], true) ? $gender : 'neutral';

        if ((string) config('ai.env.tts.provider') === 'voxcpm2') {
            return self::voxcpm2Suggestion($band, $gender, $ageYears);
        }

        if ((string) config('ai.env.tts.provider') === 'elevenlabs') {
            return self::elevenLabsSuggestion($band, $gender, $ageYears);
        }

        if ((string) config('ai.env.tts.provider') === 'replicate') {
            $voice = self::replicateVoice($band, $gender);

            if ($voice === null) {
                return null;
            }

            $label = $band === 'child'
                ? 'youthful (system voice, unverified — preview before use)'
                : 'system voice';

            return [
                'voice' => $voice,
                'note' => sprintf('Suggested for age %d (%s): %s — %s.', $ageYears, $gender, $voice, $label),
            ];
        }

        if ((string) config('ai.env.tts.provider') === 'openai') {
            // OpenAI has no child voice: for children suggest the honest
            // youthful-delivery preset on an adult voice instead.
            if ($band === 'child' || $band === 'teen') {
                $preset = $gender === 'male' ? 'youthful_boy' : 'youthful_girl';

                return [
                    'style_preset' => $preset,
                    'note' => sprintf(
                        'Age %d (%s): OpenAI ships no child voice — the "%s" preset biases delivery on an adult voice.',
                        $ageYears,
                        $gender,
                        $preset,
                    ),
                ];
            }

            $voice = match ($gender) {
                'female' => 'coral',
                'male' => 'ash',
                default => 'alloy',
            };

            return [
                'voice' => $voice,
                'note' => sprintf('Suggested adult voice for age %d (%s): %s.', $ageYears, $gender, $voice),
            ];
        }

        return null;
    }

    /**
     * ElevenLabs suggestion from the synced voice library: gender match,
     * young age labels preferred for child/teen bands, account voices
     * (always usable) and free-tier-allowed voices first. Falls back from
     * young-labeled → any gender-matched → any usable voice; an empty
     * library yields no suggestion.
     */
    private static function elevenLabsSuggestion(string $band, string $gender, int $ageYears): ?array
    {
        $genderMatch = in_array($gender, ['female', 'male'], true) ? $gender : null;

        $pick = static function (bool $youngOnly) use ($genderMatch): ?ElevenLabsVoice {
            $query = ElevenLabsVoice::query()
                ->orderByRaw("source = 'account' desc")
                ->orderByRaw('free_users_allowed desc')
                ->orderBy('name');

            if ($genderMatch !== null) {
                $query->where('gender', $genderMatch);
            }

            if ($youngOnly) {
                $query->where(static fn ($w) => $w
                    ->where('age', 'like', '%child%')
                    ->orWhere('age', 'like', '%young%')
                    ->orWhere('age', 'like', '%teen%'));
            }

            return $query->first();
        };

        $young = $band === 'child' || $band === 'teen';

        $voice = $pick($young) ?? ($young ? $pick(false) : null);

        if ($voice === null) {
            return null;
        }

        return [
            'voice' => $voice->voice_id,
            'note' => sprintf(
                'Suggested from the synced ElevenLabs library for age %d (%s): %s — preview it first; provider age/gender labels are unverified.',
                $ageYears,
                $gender,
                $voice->name,
            ),
        ];
    }

    private static function band(int $ageYears): string
    {
        return match (true) {
            $ageYears <= 12 => 'child',
            $ageYears <= 17 => 'teen',
            default => 'adult',
        };
    }

    /**
     * Local VoxCPM2 suggestion: one of the ten built-in preset voices by
     * age band + gender. Always a suggestion — the user previews and
     * confirms on the character page.
     */
    private static function voxcpm2Suggestion(string $band, string $gender, int $ageYears): ?array
    {
        $configured = (array) config('local_ai.voxcpm2.presets', []);

        $slug = match ([$band, $gender]) {
            ['child', 'male'] => 'boy-playful',
            ['child', 'female'] => 'girl-playful',
            ['child', 'neutral'] => 'girl-gentle',
            ['teen', 'male'] => 'boy-gentle',
            ['teen', 'female'] => 'female-bright',
            ['teen', 'neutral'] => 'male-expressive',
            ['adult', 'male'] => 'male-natural',
            ['adult', 'female'] => 'female-natural',
            default => 'female-natural',
        };

        if (! isset($configured[$slug])) {
            return null;
        }

        $label = $configured[$slug]['label'] ?? $slug;

        return [
            'voice' => 'preset:'.$slug,
            'note' => sprintf(
                'Suggested local preset for age %d (%s): %s. Child presets are synthesized childlike character voices (never real child samples) — preview the voice before use.',
                $ageYears,
                $gender,
                $label,
            ),
        ];
    }

    private static function replicateVoice(string $band, string $gender): ?string
    {
        $configured = (array) config('ai.replicate.tts.voices', []);

        $pick = static function (string $voice) use ($configured): ?string {
            return in_array($voice, $configured, true) ? $voice : null;
        };

        return match ([$band, $gender]) {
            ['child', 'female'] => $pick('English_PlayfulGirl'),
            ['child', 'male'] => $pick('English_Strong-WilledBoy'),
            ['child', 'neutral'] => $pick('English_AnimeCharacter'),
            ['teen', 'female'] => $pick('English_LovelyGirl'),
            ['teen', 'male'] => $pick('English_DecentYoungMan'),
            ['teen', 'neutral'] => $pick('English_AnimeCharacter'),
            ['adult', 'female'] => $pick('English_CalmWoman'),
            ['adult', 'male'] => $pick('English_PatientMan'),
            ['adult', 'neutral'] => $pick('English_FriendlyPerson'),
            default => null,
        };
    }

    /**
     * Human label for a suggested voice (provider-aware) — used by the UI.
     * ElevenLabs voice_ids are opaque, so the synced library supplies the
     * real voice name.
     */
    public static function voiceLabel(string $voice): string
    {
        if ((string) config('ai.env.tts.provider') === 'elevenlabs') {
            $name = ElevenLabsVoice::query()->where('voice_id', $voice)->value('name');

            return is_string($name) && $name !== '' ? $name : $voice;
        }

        foreach (VoiceCatalog::voiceGroups() as $group) {
            foreach ($group['options'] as $option) {
                if ($option['value'] === $voice) {
                    return $option['label'];
                }
            }
        }

        return $voice;
    }
}
