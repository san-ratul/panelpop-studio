<?php

namespace App\AI\Contracts;

use App\AI\Inputs\ImageGenerationInput;
use App\AI\Results\ImageResult;

/**
 * Freeform image generation for the Image Generation Studio: a prompt
 * composed by the user (never rewritten silently) plus generation controls
 * validated against the adapter's capability metadata.
 *
 * Pipeline adapters (character references, scene images) keep the
 * ImageProvider contract; this contract adds the studio-facing single-image
 * generation endpoint. Implement it only for providers whose generation
 * parameters the studio can expose honestly.
 */
interface GenerativeImageProvider extends ImageProvider
{
    public function imageCapabilities(): ImageGenerationCapabilities;

    public function generateImage(ImageGenerationInput $input): ImageResult;
}
