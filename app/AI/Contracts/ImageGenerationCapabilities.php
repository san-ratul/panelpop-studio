<?php

namespace App\AI\Contracts;

/**
 * Per-provider image generation capability metadata. The Image Generation
 * Studio renders ONLY the controls a provider actually supports and the
 * backend re-validates the same flags — an unsupported setting is never a
 * functional control.
 */
final class ImageGenerationCapabilities
{
    public function __construct(
        public readonly bool $negativePrompt = false,
        public readonly bool $steps = false,
        public readonly bool $guidance = false,
        public readonly bool $seed = false,
        /** Reference-image workflows (image-to-image, style transfer). */
        public readonly bool $referenceImage = false,
        /** Vary results from an input image (denoising strength). */
        public readonly bool $denoisingStrength = false,
        public readonly bool $inpainting = false,
        public readonly bool $outpainting = false,
        /** Batch of images per request. */
        public readonly bool $batch = false,
        public readonly int $minWidth = 256,
        public readonly int $maxWidth = 2048,
        public readonly int $minHeight = 256,
        public readonly int $maxHeight = 2048,
        public readonly int $minSteps = 1,
        public readonly int $maxSteps = 100,
        public readonly float $minGuidance = 1.0,
        public readonly float $maxGuidance = 10.0,
        /** Naming for the model's one supported freeform mode ('text'|'image'|'mixed'). */
        public readonly string $generationMode = 'text',
        public readonly string $notes = '',
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'negative_prompt' => $this->negativePrompt,
            'steps' => $this->steps,
            'guidance' => $this->guidance,
            'seed' => $this->seed,
            'reference_image' => $this->referenceImage,
            'denoising_strength' => $this->denoisingStrength,
            'inpainting' => $this->inpainting,
            'outpainting' => $this->outpainting,
            'batch' => $this->batch,
            'min_width' => $this->minWidth,
            'max_width' => $this->maxWidth,
            'min_height' => $this->minHeight,
            'max_height' => $this->maxHeight,
            'min_steps' => $this->minSteps,
            'max_steps' => $this->maxSteps,
            'min_guidance' => $this->minGuidance,
            'max_guidance' => $this->maxGuidance,
            'generation_mode' => $this->generationMode,
            'notes' => $this->notes,
        ];
    }
}
