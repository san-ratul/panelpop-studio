<?php

namespace Tests\Unit\Provider;

use App\AI\Exceptions\ProviderAuthException;
use App\AI\Exceptions\ProviderException;
use App\AI\Exceptions\ProviderRateLimitException;
use App\AI\Exceptions\ProviderRequestException;
use App\AI\Exceptions\ProviderSafetyRejectionException;
use App\AI\Exceptions\ProviderTimeoutException;
use App\AI\Support\ProviderHttpError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Safety-rejection detection: provider policy rejections must be recognized
 * from the structured error code first and the message shape second, while
 * rate limits, timeouts, auth errors and server failures must never classify
 * as safety rejections.
 */
final class SafetyRejectionDetectionTest extends TestCase
{
    public function test_policy_error_codes_map_to_safety_rejection(): void
    {
        foreach (['content_policy_violation', 'moderation_blocked', 'content_filter'] as $code) {
            $exception = ProviderHttpError::fromStatus(400, 'The request was not allowed.', null, $code);

            $this->assertInstanceOf(ProviderSafetyRejectionException::class, $exception, "Code {$code} must map to a safety rejection.");
            $this->assertSame(400, $exception->httpStatus);
        }
    }

    public function test_safety_message_fallback_maps_to_safety_rejection(): void
    {
        foreach ([
            'Your request was rejected by the safety system due to content policy.',
            'This request could violate our content policy.',
            'The image was blocked by content moderation.',
            'Input flagged as violating usage rules.',
        ] as $message) {
            $exception = ProviderHttpError::fromStatus(400, $message);

            $this->assertInstanceOf(ProviderSafetyRejectionException::class, $exception, "Message '{$message}' must map to a safety rejection.");
        }
    }

    public function test_safety_rejection_is_not_retryable_by_the_gateway(): void
    {
        $exception = new ProviderSafetyRejectionException('Rejected by the safety system.', 400);

        $this->assertFalse($exception->isRetryable());
        $this->assertTrue($exception->isFailFast());
        $this->assertInstanceOf(ProviderRequestException::class, $exception);
    }

    public function test_case_and_whitespace_are_normalized_for_error_codes(): void
    {
        $exception = ProviderHttpError::fromStatus(400, 'Not allowed.', null, ' Content_Policy_Violation ');

        $this->assertInstanceOf(ProviderSafetyRejectionException::class, $exception);
    }

    public function test_null_or_unknown_error_codes_do_not_classify_as_safety(): void
    {
        $this->assertNotInstanceOf(
            ProviderSafetyRejectionException::class,
            ProviderHttpError::fromStatus(400, 'Invalid request payload.', null, 'invalid_prompt'),
        );

        $this->assertNotInstanceOf(
            ProviderSafetyRejectionException::class,
            ProviderHttpError::fromStatus(400, 'Invalid request payload.'),
        );
    }

    public static function nonSafetyErrorProvider(): array
    {
        return [
            'rate limit' => [new ProviderRateLimitException('The provider rate limited the request (HTTP 429).', 30, 429)],
            'auth error' => [new ProviderAuthException('The provider rejected the API credential.', 401)],
            'timeout' => [new ProviderTimeoutException('The connection timed out before a response arrived.')],
            'server error' => [new ProviderRequestException('The provider returned an unexpected HTTP 500 response.', 500)],
            'plain bad request' => [new ProviderRequestException('The request body is not valid JSON.', 400)],
        ];
    }

    #[DataProvider('nonSafetyErrorProvider')]
    public function test_non_safety_errors_never_classify_as_safety_rejections(ProviderException $exception): void
    {
        $this->assertNotInstanceOf(ProviderSafetyRejectionException::class, $exception);
        $this->assertFalse(ProviderSafetyRejectionException::isSafetyMessage($exception->getMessage()));
    }

    public function test_transport_failure_stays_a_timeout(): void
    {
        $exception = ProviderHttpError::fromTransportFailure('cURL error 28: Operation timed out.');

        $this->assertInstanceOf(ProviderTimeoutException::class, $exception);
        $this->assertNotInstanceOf(ProviderSafetyRejectionException::class, $exception);
    }

    public static function ambiguousMessageProvider(): array
    {
        return [
            'rate limit wording' => ['Too many requests, slow down (429).'],
            'insufficient credits' => ['You have insufficient credits for this model.'],
            'auth wording' => ['Incorrect API key provided.'],
            'server wording' => ['The server had an error while processing your request.'],
            'empty message' => [''],
        ];
    }

    #[DataProvider('ambiguousMessageProvider')]
    public function test_message_matcher_stays_narrow(string $message): void
    {
        $this->assertFalse(ProviderSafetyRejectionException::isSafetyMessage($message));
    }

    public function test_from_provider_error_helper_returns_null_for_non_safety(): void
    {
        $this->assertNull(ProviderSafetyRejectionException::fromProviderError(429, 'Rate limit exceeded.', null));
        $this->assertNull(ProviderSafetyRejectionException::fromProviderError(400, 'Invalid size parameter.', null));
        $this->assertNotNull(ProviderSafetyRejectionException::fromProviderError(400, 'Blocked by moderation.', 'moderation_blocked'));
    }
}
