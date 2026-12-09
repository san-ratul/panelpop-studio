<?php

namespace App\AI\Prompts;

use App\AI\Inputs\PromptSafetyRewriteBrief;

/**
 * Prompt for the safety-prompt-recovery rewrite: the text model rewrites an
 * image prompt that the image provider's safety system rejected into a
 * genuinely safer, original prompt.
 *
 * Hard rules: the rewrite must NOT try to sneak rejected content past the
 * safety system — it removes/replaces problematic wording, replaces protected
 * character names with generic original visual descriptions and keeps the
 * scene's narrative purpose, setting, mood, composition, lighting and
 * character roles intact. No new characters, objects or story events.
 */
final class PromptSafetyRewritePromptBuilder
{
    /**
     * @return array{system: string, user: string}
     */
    public function messages(PromptSafetyRewriteBrief $brief): array
    {
        $system = <<<'SYSTEM'
            You rewrite image-generation prompts that an image provider's safety system rejected.
            You produce a genuinely safer, ORIGINAL prompt — you never try to bypass safety rules or disguise rejected content.
            Rules:
            - Keep the same narrative purpose, setting, mood, composition, lighting and visual intent.
            - Keep each character's narrative role and their relevant visual attributes.
            - PRESERVE every character's physical appearance EXACTLY as described (build, size, height, hair, beard, glasses, clothing and their colors). Do not soften, generalize, beautify or change any visual descriptor; only replace the protected NAME with a neutral role label (e.g. "a giant gamekeeper") and keep every other appearance word attached to that character unchanged.
            - Remove or replace wording that could trigger a safety or content-policy rejection (violence, gore, weapons, alcohol, scary or suggestive elements) with calm, family-friendly alternatives.
            - Replace copyrighted or trademarked character names (people, films, books, games) with generic, original visual descriptions of the same character type. Never reproduce recognizable protected character designs.
            - Never add new characters, objects or story events.
            - Return ONLY the rewritten image prompt as the "prompt" field — no explanations, no quotes around it.
            SYSTEM;

        $kind = $brief->kind === 'character_reference'
            ? 'character reference sheet (one character, plain background)'
            : 'scene illustration';

        $user = sprintf(
            "The following image prompt for a %s was rejected by the image provider's safety system.\n\nRejection reason: %s\n\nRejected prompt:\n%s\n\nReturn JSON: {\"prompt\": \"<rewritten safe prompt>\"}",
            $kind,
            mb_substr(trim($brief->reason) !== '' ? trim($brief->reason) : 'content policy violation', 0, 400),
            mb_substr(trim($brief->prompt), 0, 4000),
        );

        return ['system' => $system, 'user' => $user];
    }
}
