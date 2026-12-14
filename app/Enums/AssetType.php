<?php

namespace App\Enums;

enum AssetType: string
{
    case CharacterReference = 'character_reference';
    case SceneImage = 'scene_image';
    /** Freeform Image-Generation-Studio result (not tied to a scene). */
    case StudioImage = 'studio_image';
    case SceneClip = 'scene_clip';
    case VoiceAudio = 'voice_audio';
    case Music = 'music';
    case Sfx = 'sfx';
    case Video = 'video';
    case Thumbnail = 'thumbnail';
    case Subtitle = 'subtitle';
}
