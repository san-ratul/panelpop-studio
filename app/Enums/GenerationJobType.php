<?php

namespace App\Enums;

enum GenerationJobType: string
{
    case StoryGeneration = 'story_generation';
    case ScenePlanning = 'scene_planning';
    case CharacterReference = 'character_reference';
    case SceneImage = 'scene_image';
    /** Freeform Image-Generation-Studio generation (not scene-bound). */
    case ImageStudio = 'image_studio';
    case SceneVideo = 'scene_video';
    case VoiceGeneration = 'voice_generation';
    case MusicGeneration = 'music_generation';
    case VideoRender = 'video_render';
    /** Video Editor timeline export (FFmpeg render from the saved timeline). */
    case TimelineExport = 'timeline_export';
    /** Dialogue-driven lip sync for one scene (MuseTalk adapter). */
    case LipSync = 'lip_sync';
    case Thumbnail = 'thumbnail';
    case SubtitleExport = 'subtitle_export';

    /**
     * One-click full-video orchestration (the pipeline that drives every
     * other stage automatically after a single confirmation).
     */
    case FullVideoPipeline = 'full_video_pipeline';
}
