<?php

namespace App\AI\Exceptions;

/**
 * A provider-side rejection/failure tied to one HTTP request (4xx rejections
 * fail fast, 5xx is retryable by the gateway). Extended by
 * ProviderSafetyRejectionException for policy/safety rejections.
 */
class ProviderRequestException extends ProviderException
{
    public function isRetryable(): bool
    {
        return ($this->httpStatus ?? 0) >= 500;
    }
}
