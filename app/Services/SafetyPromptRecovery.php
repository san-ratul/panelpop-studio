<?php

namespace App\Services;

use App\AI\Exceptions\ProviderException;
use App\AI\Exceptions\ProviderSafetyRejectionException;
use App\AI\Inputs\CharacterBrief;
use App\AI\Inputs\PromptSafetyRewriteBrief;
use App\AI\Inputs\SceneBrief;
use App\AI\Prompts\ImagePromptBuilder;
use App\AI\ProviderCallContext;
use App\AI\ProviderGateway;
use App\AI\ProviderManager;
use App\AI\ResolvedProvider;
use App\AI\Results\ImageResult;
use App\AI\Results\RewrittenPrompt;
use App\Enums\ProviderCapability;
use App\Enums\ProviderOperation;
use App\Models\GenerationJob;
use App\Models\Project;
use Closure;

/**
 * Safety Prompt Recovery for image generation (feature spec):
 *
 * When the image provider rejects a prompt for safety/policy reasons, the
 * configured TEXT provider rewrites the prompt into a genuinely safer,
 * original one (same narrative purpose, setting, mood, composition, lighting
 * and character roles; protected names replaced with generic descriptions)
 * and image generation is retried with it — at most MAX_REWRITES rewrites,
 * never an unbounded retry. Every rejection, rewrite and the final status are
 * recorded as an auditable history. Only safety rejections go through this
 * mechanism; every other error propagates to the caller's normal failure path.
 */
final class SafetyPromptRecovery
{
    /** Maximum automatic prompt rewrites per generation job (spec §4). */
    public const MAX_REWRITES = 2;

    public function __construct(
        private readonly ProviderManager $manager,
        private readonly ProviderGateway $gateway,
        private readonly ImagePromptBuilder $imagePrompts,
    ) {}

    /**
     * @param  list<CharacterBrief>  $references
     */
    public function sceneImage(
        Project $project,
        GenerationJob $job,
        ResolvedProvider $image,
        ProviderCallContext $context,
        SceneBrief $scene,
        array $references,
        ?string $promptOverride = null,
    ): SafetyRecoveryOutcome {
        $original = $promptOverride ?? $this->imagePrompts->scenePrompt($scene, $references);

        return $this->run(
            $project,
            $job,
            $context,
            'scene_image',
            $original,
            count($references),
            fn (string $prompt): ImageResult => $this->image($image, $context, 'scene_image', $prompt, count($references),
                fn (): ImageResult => $image->imageAdapter()->generateSceneImage($scene, $references, $prompt)),
        );
    }

    public function characterReference(
        Project $project,
        GenerationJob $job,
        ResolvedProvider $image,
        ProviderCallContext $context,
        CharacterBrief $character,
        string $style,
        ?string $promptOverride = null,
    ): SafetyRecoveryOutcome {
        $original = $promptOverride ?? $this->imagePrompts->characterReferencePrompt($character, $style);

        return $this->run(
            $project,
            $job,
            $context,
            'character_reference',
            $original,
            0,
            fn (string $prompt): ImageResult => $this->image($image, $context, 'character_reference', $prompt, 0,
                fn (): ImageResult => $image->imageAdapter()->generateCharacterReference($character, $style, $prompt)),
        );
    }

    /**
     * Bounded recovery loop: attempt → on safety rejection rewrite → retry.
     * Non-safety provider errors are never intercepted and bubble up.
     *
     * @param  Closure(string): ImageResult  $generate  One gateway-wrapped image attempt with an explicit prompt.
     */
    private function run(
        Project $project,
        GenerationJob $job,
        ProviderCallContext $context,
        string $kind,
        string $originalPrompt,
        int $referenceCount,
        Closure $generate,
    ): SafetyRecoveryOutcome {
        $history = [];
        $prompt = $originalPrompt;
        $rewrites = 0;
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $result = $generate($prompt);

                return new SafetyRecoveryOutcome(true, $result, $originalPrompt, $prompt, $rewrites, null, $history);
            } catch (ProviderSafetyRejectionException $exception) {
                $history[] = [
                    'type' => 'image_rejected',
                    'attempt' => $attempt,
                    'prompt' => $prompt,
                    'error_class' => $exception::class,
                    'error_message' => mb_substr($exception->getMessage(), 0, 500),
                ];

                if ($rewrites >= self::MAX_REWRITES) {
                    return new SafetyRecoveryOutcome(false, null, $originalPrompt, $prompt, $rewrites, $exception, $history);
                }

                [$rewritten, $rewriteError] = $this->rewrite(
                    $project, $job, $context, $kind, $prompt, $exception, $history, $rewrites + 1,
                );

                if ($rewriteError !== null) {
                    return new SafetyRecoveryOutcome(false, null, $originalPrompt, $prompt, $rewrites, $rewriteError, $history);
                }

                // A completed rewrite call counts against the cap. The
                // rewritten prompt is always attempted — even when it happens
                // to equal the rejected one, the cap bounds the loop.
                $rewrites++;

                if (trim($rewritten) === '') {
                    $error = new ProviderSafetyRejectionException(
                        'The safety rewrite produced an empty prompt.',
                        $exception->httpStatus,
                    );
                    $history[] = [
                        'type' => 'rewrite_unusable',
                        'rewrite' => $rewrites,
                        'error_class' => $error::class,
                        'error_message' => mb_substr($error->getMessage(), 0, 500),
                    ];

                    return new SafetyRecoveryOutcome(false, null, $originalPrompt, $prompt, $rewrites, $error, $history);
                }

                $prompt = $rewritten;
            }
        }
    }

    /**
     * One image attempt through the standard gateway path (budget guard, cost
     * ledger, provider-level retries for retryable errors).
     */
    private function image(
        ResolvedProvider $image,
        ProviderCallContext $context,
        string $kind,
        string $prompt,
        int $referenceCount,
        Closure $operation,
    ): ImageResult {
        /** @var ImageResult */
        return $this->gateway->call(
            $image,
            ['kind' => $kind, 'prompt_chars' => mb_strlen($prompt), 'reference_count' => $referenceCount],
            $operation,
            $context,
        );
    }

    /**
     * Rewrites the rejected prompt via the configured text provider (through
     * the gateway so budget + cost accounting apply). Returns
     * [rewritten prompt, null] or [null, the rewrite failure].
     *
     * @param  list<array<string, mixed>>  $history  Passed by reference; events are appended.
     * @return array{0: ?string, 1: ?ProviderException}
     */
    private function rewrite(
        Project $project,
        GenerationJob $job,
        ProviderCallContext $context,
        string $kind,
        string $prompt,
        ProviderSafetyRejectionException $rejection,
        array &$history,
        int $rewriteNumber,
    ): array {
        $brief = new PromptSafetyRewriteBrief(
            kind: $kind,
            prompt: $prompt,
            reason: $rejection->getMessage(),
        );

        try {
            $resolved = $this->manager->resolve(ProviderCapability::Text, $project);

            /** @var RewrittenPrompt $result */
            $result = $this->gateway->call(
                $resolved,
                ['kind' => 'prompt_safety_rewrite', 'text_chars' => mb_strlen($brief->prompt)],
                fn (): RewrittenPrompt => $resolved->textAdapter()->rewriteImagePromptForSafety($brief),
                new ProviderCallContext(
                    $project->id,
                    $job->id,
                    $project->user_id,
                    ProviderOperation::PromptSafetyRewrite,
                    $context->videoId,
                ),
            );
        } catch (ProviderException $exception) {
            $history[] = [
                'type' => 'rewrite_failed',
                'rewrite' => $rewriteNumber,
                'error_class' => $exception::class,
                'error_message' => mb_substr($exception->getMessage(), 0, 500),
            ];

            return [null, $exception];
        }

        $history[] = [
            'type' => 'prompt_rewritten',
            'rewrite' => $rewriteNumber,
            'prompt' => $result->prompt,
        ];

        return [$result->prompt, null];
    }
}
