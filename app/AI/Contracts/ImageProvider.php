<?php

namespace App\AI\Contracts;

use App\AI\Inputs\CharacterBrief;
use App\AI\Inputs\SceneBrief;
use App\AI\Results\ImageResult;

interface ImageProvider
{
    /**
     * $promptOverride replaces the adapter-composed prompt (safety recovery:
     * the adjusted prompt is sent verbatim instead of the composed one).
     */
    public function generateCharacterReference(CharacterBrief $character, string $style, ?string $promptOverride = null): ImageResult;

    /**
     * @param  list<CharacterBrief>  $characterReferences
     */
    public function generateSceneImage(SceneBrief $scene, array $characterReferences, ?string $promptOverride = null): ImageResult;
}
