<?php

namespace App\Enums;

/**
 * Billable operation categories, finer-grained than ProviderCapability:
 * one capability can serve several differently-priced operations (e.g. the
 * text capability covers story generation, scene planning and video
 * metadata). The value is persisted on provider_calls.operation so analytics
 * can group spend per operation without guessing from generation job types.
 */
enum ProviderOperation: string
{
    case Story = 'story';
    case ScenePlanning = 'scene_planning';
    case VideoMetadata = 'video_metadata';
    case CharacterReference = 'character_reference';
    case SceneImage = 'scene_image';
    /** Freeform Image-Generation-Studio generation. */
    case StudioImage = 'studio_image';
    case SceneVideo = 'scene_video';
    case NarrationTts = 'narration_tts';
    case DialogueTts = 'dialogue_tts';
    case VoicePreview = 'voice_preview';
    case DialogueVoiceAssignment = 'dialogue_voice_assignment';
    case PromptSafetyRewrite = 'prompt_safety_rewrite';
    case MusicGeneration = 'music_generation';

    /**
     * The capability whose provider contract serves this operation.
     */
    public function capability(): ProviderCapability
    {
        return match ($this) {
            self::Story, self::ScenePlanning, self::VideoMetadata, self::DialogueVoiceAssignment, self::PromptSafetyRewrite => ProviderCapability::Text,
            self::CharacterReference, self::SceneImage, self::StudioImage => ProviderCapability::Image,
            self::SceneVideo => ProviderCapability::Video,
            self::NarrationTts, self::DialogueTts, self::VoicePreview => ProviderCapability::Tts,
            self::MusicGeneration => ProviderCapability::Music,
        };
    }
}
