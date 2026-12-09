<?php

namespace App\AI\Inputs;

/**
 * Asks the text provider to rewrite an image prompt that a provider's safety
 * system rejected, producing a genuinely safer original prompt that keeps the
 * same narrative purpose, setting, mood, composition and visual intent.
 */
final class PromptSafetyRewriteBrief
{
    /**
     * @param  string  $kind  Image operation the prompt belongs to ('scene_image' | 'character_reference').
     * @param  string  $prompt  The full image prompt that was rejected.
     * @param  string  $reason  Sanitized provider rejection message (no secrets).
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $prompt,
        public readonly string $reason,
    ) {}
}
