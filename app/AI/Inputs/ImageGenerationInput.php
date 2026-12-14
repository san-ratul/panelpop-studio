<?php

namespace App\AI\Inputs;

/**
 * Freeform Image-Generation-Studio request. The prompt is sent VERBATIM
 * (the studio may visually offer an enhanced draft, but the user's own
 * prompt text is never silently overwritten). Width/height/steps/guidance/
 * seed are validated by the adapter against its capability metadata —
 * unsupported settings must not be sent at all.
 */
final class ImageGenerationInput
{
    public function __construct(
        public readonly string $prompt,
        public readonly ?string $negativePrompt = null,
        public readonly int $width = 1024,
        public readonly int $height = 1024,
        public readonly int $steps = 30,
        public readonly float $guidance = 3.0,
        /** Fixed seed, or null for the provider's random default. */
        public readonly ?int $seed = null,
        /** 1–4 images per request when the provider supports batching. */
        public readonly int $numImages = 1,
        /** Reference image (artifact disk path) for image-to-image providers. */
        public readonly ?string $referenceDisk = null,
        public readonly ?string $referencePath = null,
        public readonly float $referenceStrength = 0.5,
        /** Studio-side descriptive kind recorded in result metadata. */
        public readonly string $kind = 'studio',
    ) {}
}
