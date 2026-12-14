<?php

namespace App\AI\LocalAi;

use App\AI\Exceptions\ProviderException;
use App\AI\Support\SecretRedactor;

/**
 * Local AI service error. Transport failures (service not reachable) are
 * retryable so the gateway backoff loop applies; explicit service errors
 * (bad input, model failure) are fail-fast so a broken input is not retried.
 */
final class LocalAiException extends ProviderException
{
    public function __construct(
        string $message,
        ?int $httpStatus = null,
        private readonly bool $retryable = false,
    ) {
        parent::__construct($message, $httpStatus);
    }

    public static function unreachable(string $message): self
    {
        return new self($message, 503, true);
    }

    public static function service(string $message, int $status = 500): self
    {
        return new self($message, $status, false);
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    public static function sanitize(string $message): string
    {
        return mb_substr(SecretRedactor::message($message), 0, 500);
    }
}
