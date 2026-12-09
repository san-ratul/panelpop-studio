<?php

namespace App\AI\Results;

/**
 * A safety-adjusted image prompt produced by the text provider. Carries
 * usage/cost so the rewrite call is accounted like every other provider call.
 */
final class RewrittenPrompt implements ProviderResult
{
    use ReadsResultMeta;

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $prompt,
        public readonly ?ProviderUsage $usage = null,
        public readonly ?float $costActual = null,
        public readonly array $meta = [],
    ) {}

    public function usage(): ?ProviderUsage
    {
        return $this->usage;
    }

    public function costActual(): ?float
    {
        return $this->costActual;
    }
}
