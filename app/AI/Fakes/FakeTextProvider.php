<?php

namespace App\AI\Fakes;

use App\AI\Contracts\TextProvider;
use App\AI\Inputs\DialogueVoiceAssignmentBrief;
use App\AI\Inputs\PromptSafetyRewriteBrief;
use App\AI\Inputs\ScenePlanConstraints;
use App\AI\Inputs\StoryBrief;
use App\AI\Inputs\VideoMetadataBrief;
use App\AI\Results\DialogueVoiceAssignments;
use App\AI\Results\PlannedScene;
use App\AI\Results\PlannedVoiceAssignment;
use App\AI\Results\ProviderUsage;
use App\AI\Results\RewrittenPrompt;
use App\AI\Results\ScenePlan;
use App\AI\Results\StoryDraft;
use App\AI\Results\VideoMetadata;
use App\Enums\ProviderCapability;

final class FakeTextProvider implements TextProvider
{
    public const MODEL = 'fake-text-1';

    /**
     * Deterministic rewrite replacements for the safety-prompt recovery
     * (protected names → generic original descriptions, risky wording →
     * family-friendly equivalents).
     */
    private const SAFE_REWRITES = [
        'Rubeus Hagrid' => 'a kindly giant gamekeeper with a wild beard',
        'Hagrid' => 'a kindly giant gamekeeper with a wild beard',
        'bloody' => 'paint-covered',
        'blood' => 'paint',
        'gore' => 'paint splashes',
        'weapon' => 'wooden tool',
        'knife' => 'wooden tool',
        'gun' => 'water hose',
        'skull' => 'round stone',
    ];

    public function __construct(private readonly FakeProviderScenario $scenario) {}

    public function generateStory(StoryBrief $brief): StoryDraft
    {
        $this->scenario->throwIfFailure(ProviderCapability::Text);

        return new StoryDraft(
            title: 'The Deterministic Robot',
            fullText: 'A small robot paints cartoon panels every night. One morning the panels come to life and thank the robot. The robot learns that patient, repeated work creates joy.',
            logline: 'A scripted fake story used to exercise the provider layer.',
            usage: new ProviderUsage(inputTokens: 42, outputTokens: 1337),
            costActual: 0.001234,
            meta: ['provider' => 'fake', 'model' => self::MODEL, 'id' => 'fake-story-1'],
        );
    }

    public function generateVideoMetadata(VideoMetadataBrief $brief): VideoMetadata
    {
        $this->scenario->throwIfFailure(ProviderCapability::Text);

        return new VideoMetadata(
            title: 'The Night the Painted Panels Came Alive',
            description: 'A small robot paints cartoon panels every night — until one morning the panels come to life and thank him. A warm cartoon short about patient, repeated work. '
                .'Deterministic fake metadata for testing.',
            usage: new ProviderUsage(inputTokens: 210, outputTokens: 96),
            costActual: 0.000421,
            meta: ['provider' => 'fake', 'model' => self::MODEL, 'id' => 'fake-metadata-1'],
        );
    }

    public function planScenes(StoryDraft $story, ScenePlanConstraints $constraints): ScenePlan
    {
        $this->scenario->throwIfFailure(ProviderCapability::Text);

        if ($this->scenario->invalidPlanRequested()) {
            return new ScenePlan(
                scenes: [
                    new PlannedScene(1, 200.0, 'A tidy workshop at night.', 'Cartoon workshop interior at night.', 'Narration that is far too long for one scene.'),
                ],
                usage: new ProviderUsage(inputTokens: 84, outputTokens: 640),
                costActual: 0.002345,
                meta: ['provider' => 'fake', 'model' => self::MODEL, 'id' => 'fake-plan-invalid'],
            );
        }

        $sceneCount = 3;
        $perScene = round($constraints->targetDurationSeconds / $sceneCount, 2);

        $scenes = [
            new PlannedScene(1, $perScene, 'A tidy workshop at night, moonlight through the window.', 'Cartoon workshop interior at night, moonlight, small robot painting panels, '.$constraints->targetDurationSeconds.' second pacing.', 'Every night, the little robot painted new cartoon panels.', [], 'Speak in a warm, calm narrator tone with a gentle bedtime-story pace.'),
            new PlannedScene(2, $perScene, 'The workshop at sunrise, panels glowing on the wall.', 'Cartoon workshop at sunrise, cartoon panels coming to life, happy colors.', 'One morning, the painted panels began to glow.', [], 'Speak with rising wonder and light, building excitement.'),
            new PlannedScene(3, $perScene, 'The workshop in daylight, robot and characters together.', 'Cartoon robot celebrating with painted cartoon characters, confetti.', 'The characters thanked him, and the robot smiled.', [], 'Speak in a happy, warm and satisfied tone.'),
        ];

        return new ScenePlan(
            scenes: $scenes,
            usage: new ProviderUsage(inputTokens: 84, outputTokens: 640),
            costActual: 0.002345,
            meta: ['provider' => 'fake', 'model' => self::MODEL, 'id' => 'fake-plan-1'],
        );
    }

    public function assignDialogueVoices(DialogueVoiceAssignmentBrief $brief): DialogueVoiceAssignments
    {
        $this->scenario->throwIfFailure(ProviderCapability::Text);

        $assignments = [];

        foreach ($brief->lines as $line) {
            $currentSpeaker = $line['current_speaker'] ?? null;
            $knownNames = array_map(
                static fn (array $character): string => (string) $character['name'],
                $brief->characters,
            );

            // Deterministic policy: keep the current speaker when known,
            // otherwise the first character; lines without any current
            // speaker and without characters stay with the narrator.
            $speaker = null;

            if ($currentSpeaker !== null && in_array($currentSpeaker, $knownNames, true)) {
                $speaker = $currentSpeaker;
            } elseif ($knownNames !== []) {
                $speaker = $knownNames[0];
            }

            $assignments[] = new PlannedVoiceAssignment(
                lineId: (int) $line['id'],
                speakerName: $speaker,
                emotion: 'neutral',
                voiceInstructions: 'Speak in a clear, friendly cartoon tone.',
            );
        }

        return new DialogueVoiceAssignments(
            assignments: $assignments,
            usage: new ProviderUsage(inputTokens: 120, outputTokens: 260),
            costActual: 0.000321,
            meta: ['provider' => 'fake', 'model' => self::MODEL, 'id' => 'fake-voice-assignment-1'],
        );
    }

    public function rewriteImagePromptForSafety(PromptSafetyRewriteBrief $brief): RewrittenPrompt
    {
        $this->scenario->throwIfFailure(ProviderCapability::Text);

        $prompt = $brief->prompt;

        foreach (self::SAFE_REWRITES as $needle => $replacement) {
            $prompt = str_ireplace($needle, $replacement, $prompt);
        }

        return new RewrittenPrompt(
            prompt: trim($prompt),
            usage: new ProviderUsage(inputTokens: 180, outputTokens: 320),
            costActual: 0.000279,
            meta: ['provider' => 'fake', 'model' => self::MODEL, 'id' => 'fake-safety-rewrite-1'],
        );
    }
}
