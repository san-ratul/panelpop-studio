<?php

namespace App\AI\Exceptions;

/**
 * The provider refused the request on safety/policy grounds (content policy
 * violation, safety system rejection, moderation block) — not a transport,
 * quota or infrastructure failure. Never retried verbatim: the caller must
 * change the prompt (SafetyPromptRecovery) or give up.
 */
final class ProviderSafetyRejectionException extends ProviderRequestException
{
    /** Structured provider error codes that unambiguously mean policy rejection. */
    private const POLICY_ERROR_CODES = ['content_policy_violation', 'moderation_blocked', 'content_filter'];

    /** Message fragments that indicate a policy rejection when no structured code exists. */
    private const POLICY_MESSAGE_PATTERNS = [
        'safety system',
        'content policy',
        'content_policy',
        'content moderation',
        'moderation policy',
        'flagged as violating',
        'organization.safety',
        'rejected by our safety',
    ];

    /**
     * True when the structured provider error code indicates a safety/policy
     * rejection. Preferred over message matching: provider codes are stable.
     */
    public static function isPolicyErrorCode(?string $errorCode): bool
    {
        if ($errorCode === null) {
            return false;
        }

        $normalized = mb_strtolower(trim($errorCode));

        return in_array($normalized, self::POLICY_ERROR_CODES, true);
    }

    /**
     * Message-shape fallback for providers that only surface the reason as
     * text. Deliberately narrow: rate limits, timeouts, auth and server
     * failures must never match.
     */
    public static function isSafetyMessage(string $message): bool
    {
        $haystack = mb_strtolower($message);

        foreach (self::POLICY_MESSAGE_PATTERNS as $pattern) {
            if (str_contains($haystack, $pattern)) {
                return true;
            }
        }

        return false;
    }

    public static function fromProviderError(int $status, string $sanitizedMessage, ?string $errorCode): ?self
    {
        if (self::isPolicyErrorCode($errorCode) || self::isSafetyMessage($sanitizedMessage)) {
            return new self($sanitizedMessage, $status);
        }

        return null;
    }
}
