<?php

namespace App\AI\Providers\OpenAI;

/**
 * JSON Schemas sent as strict Structured Outputs `text.format` schemas
 * (https://platform.openai.com/docs/guides/structured-outputs, verified 2026-10-28).
 *
 * Strict mode requires every property to be listed in `required` and
 * `additionalProperties` to be false on every object.
 */
final class OpenAISchemas
{
    /**
     * @return array<string, mixed>
     */
    public static function story(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => [
                    'type' => 'string',
                    'description' => 'Short catchy story title, at most 120 characters.',
                ],
                'logline' => [
                    'type' => 'string',
                    'description' => 'One-sentence summary of the story, at most 300 characters.',
                ],
                'full_text' => [
                    'type' => 'string',
                    'description' => 'The complete story in English prose.',
                ],
            ],
            'required' => ['title', 'logline', 'full_text'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function videoMetadata(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => [
                    'type' => 'string',
                    'description' => 'Video title for the selected platform(s), at most 100 characters, plain text without Markdown or JSON.',
                ],
                'description' => [
                    'type' => 'string',
                    'description' => 'Video description faithfully summarizing the story for the selected platform(s), at most 2200 characters, plain text without Markdown fences or JSON.',
                ],
            ],
            'required' => ['title', 'description'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function dialogueVoiceAssignment(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'assignments' => [
                    'type' => 'array',
                    'description' => 'One entry per input dialogue line, using the same line ids.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'line_id' => [
                                'type' => 'integer',
                                'description' => 'The input line id.',
                            ],
                            'speaker' => [
                                'type' => 'string',
                                'description' => 'The speaking character name exactly as provided, or the literal word narrator.',
                            ],
                            'emotion' => [
                                'type' => ['string', 'null'],
                                'description' => 'One-word emotional tone of the line, e.g. happy, sad, angry, scared, excited, whisper, calm, neutral.',
                            ],
                            'voice_instructions' => [
                                'type' => ['string', 'null'],
                                'description' => 'Short contextual delivery instruction (tone, energy, pace) consistent with the emotion.',
                            ],
                        ],
                        'required' => ['line_id', 'speaker', 'emotion', 'voice_instructions'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['assignments'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function promptSafetyRewrite(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'prompt' => [
                    'type' => 'string',
                    'description' => 'The rewritten, genuinely safer image prompt. Same narrative purpose, setting, mood, composition, lighting and character roles; no protected character names or recognizable protected designs; no new characters, objects or story events; no safety-rule bypass attempts. Plain text only.',
                ],
            ],
            'required' => ['prompt'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function scenePlan(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'characters' => [
                    'type' => 'array',
                    'description' => 'Every named character that appears in the plan.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => [
                                'type' => 'string',
                                'description' => 'Character name, at most 120 characters.',
                            ],
                            'description' => [
                                'type' => 'string',
                                'description' => 'Visual description: species, body shape, clothing, colors.',
                            ],
                            'consistency_notes' => [
                                'type' => ['string', 'null'],
                                'description' => 'Style anchors to keep the character recognizable across scenes.',
                            ],
                        ],
                        'required' => ['name', 'description', 'consistency_notes'],
                        'additionalProperties' => false,
                    ],
                ],
                'scenes' => [
                    'type' => 'array',
                    'description' => 'Ordered scenes; durations must sum exactly to the target duration.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'number' => [
                                'type' => 'integer',
                                'description' => '1-based scene order.',
                            ],
                            'duration_seconds' => [
                                'type' => 'number',
                                'description' => 'Scene duration in seconds, between 0.5 and 120.',
                            ],
                            'background_description' => [
                                'type' => 'string',
                                'description' => 'What the scene background shows.',
                            ],
                            'image_prompt' => [
                                'type' => 'string',
                                'description' => 'Prompt for a vertical 9:16 cartoon illustration of this scene.',
                            ],
                            'narration_text' => [
                                'type' => ['string', 'null'],
                                'description' => 'Narrator voice-over text for this scene, or null when the mode has no narration.',
                            ],
                            'narration_voice_instructions' => [
                                'type' => ['string', 'null'],
                                'description' => 'Delivery instruction for the narrator on this scene (tone, pace, emotion), at most 4096 characters. Null when the scene has no narration.',
                            ],
                            'motion' => [
                                'type' => ['object', 'null'],
                                'description' => 'Scene-specific motion direction for the animated video: what the characters physically DO, how the camera moves, and how the environment moves. Must be specific to this scene\'s story beat (never the same generic movement twice).',
                                'properties' => [
                                    'action' => [
                                        'type' => ['string', 'null'],
                                        'description' => 'Character actions, expressions and body movement in this scene, including interactions between characters (e.g. who turns, who wakes, who gestures).',
                                    ],
                                    'camera' => [
                                        'type' => ['string', 'null'],
                                        'description' => 'Camera movement for the scene (e.g. stable with subtle push-in, slow pan left, gentle handheld).',
                                    ],
                                    'environment' => [
                                        'type' => ['string', 'null'],
                                        'description' => 'Environmental movement (e.g. clouds drifting, curtains swaying, rain falling, crowd in background).',
                                    ],
                                ],
                                'required' => ['action', 'camera', 'environment'],
                                'additionalProperties' => false,
                            ],
                            'dialogue' => [
                                'type' => 'array',
                                'description' => 'Spoken lines in order; empty when the mode has no dialogue.',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'character_name' => [
                                            'type' => 'string',
                                            'description' => 'Must match a character from the characters array.',
                                        ],
                                        'text' => [
                                            'type' => 'string',
                                            'description' => 'The spoken line.',
                                        ],
                                        'emotion' => [
                                            'type' => ['string', 'null'],
                                            'description' => 'One-word emotional tone of this line, e.g. happy, sad, angry, scared, excited, whisper, calm, neutral.',
                                        ],
                                        'voice_instructions' => [
                                            'type' => ['string', 'null'],
                                            'description' => 'Contextual delivery instruction for THIS line (tone, energy, pace, emotion), at most 4096 characters.',
                                        ],
                                    ],
                                    'required' => ['character_name', 'text', 'emotion', 'voice_instructions'],
                                    'additionalProperties' => false,
                                ],
                            ],
                        ],
                        'required' => ['number', 'duration_seconds', 'background_description', 'image_prompt', 'narration_text', 'narration_voice_instructions', 'motion', 'dialogue'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['characters', 'scenes'],
            'additionalProperties' => false,
        ];
    }
}
