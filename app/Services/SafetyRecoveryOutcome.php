<?php

namespace App\Services;

use App\AI\Exceptions\ProviderException;
use App\AI\Results\ImageResult;

/**
 * Terminal result of one SafetyPromptRecovery run: the generated image (on
 * success) plus the full audit history of the recovery process — the original
 * prompt, every rewritten prompt, each provider rejection and the final
 * status. The history is persisted on the generation job row and (summary) on
 * the produced asset so the UI can show "Prompt adjusted for safety" and the
 * user can inspect and edit the adjusted prompt.
 */
final class SafetyRecoveryOutcome
{
    /**
     * @param  list<array<string, mixed>>  $history  Audit events in order.
     */
    public function __construct(
        public readonly bool $succeeded,
        public readonly ?ImageResult $result,
        public readonly string $originalPrompt,
        public readonly string $finalPrompt,
        public readonly int $rewrites,
        public readonly ?ProviderException $error,
        public readonly array $history,
    ) {}

    public function adjusted(): bool
    {
        return $this->rewrites > 0;
    }

    /**
     * Persistable summary + audit history (prompts are product content, safe
     * to store on the job row; provider credentials/raw payloads never enter).
     *
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return [
            'adjusted' => $this->adjusted(),
            'rewrites' => $this->rewrites,
            'original_prompt' => $this->originalPrompt,
            'final_prompt' => $this->finalPrompt,
            'history' => $this->history,
        ];
    }
}
