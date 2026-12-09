<?php

namespace App\AI\Support;

use App\AI\Exceptions\ProviderAuthException;
use App\AI\Exceptions\ProviderException;
use App\AI\Exceptions\ProviderRateLimitException;
use App\AI\Exceptions\ProviderRequestException;
use App\AI\Exceptions\ProviderSafetyRejectionException;
use App\AI\Exceptions\ProviderTimeoutException;

final class ProviderHttpError
{
    public static function fromStatus(int $status, string $sanitizedMessage, ?string $retryAfterHeader = null, ?string $errorCode = null): ProviderException
    {
        // Safety/policy rejections are classified from the provider's
        // structured error code first, with the message shape as fallback —
        // before any retryability decision (they are never retried as-is).
        $safety = ProviderSafetyRejectionException::fromProviderError($status, $sanitizedMessage, $errorCode);

        if ($safety !== null) {
            return $safety;
        }

        if ($status === 401 || $status === 403) {
            return new ProviderAuthException($sanitizedMessage, $status);
        }

        if ($status === 429) {
            return new ProviderRateLimitException($sanitizedMessage, self::parseRetryAfterSeconds($retryAfterHeader), $status);
        }

        if ($status === 408) {
            return new ProviderTimeoutException($sanitizedMessage, $status);
        }

        return new ProviderRequestException($sanitizedMessage, $status);
    }

    public static function fromTransportFailure(string $message): ProviderException
    {
        return new ProviderTimeoutException($message);
    }

    public static function parseRetryAfterSeconds(?string $header): ?int
    {
        if ($header === null) {
            return null;
        }

        $trimmed = trim($header);

        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            return (int) $trimmed;
        }

        $timestamp = strtotime($trimmed);

        if ($timestamp === false) {
            return null;
        }

        return max(0, $timestamp - time());
    }
}
