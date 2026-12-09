<?php

namespace App\AI\Fakes;

use App\AI\Exceptions\ProviderAuthException;
use App\AI\Exceptions\ProviderRateLimitException;
use App\AI\Exceptions\ProviderRequestException;
use App\AI\Exceptions\ProviderSafetyRejectionException;
use App\AI\Exceptions\ProviderTimeoutException;
use App\Enums\ProviderCapability;

final class FakeProviderScenario
{
    private const DEFAULT = '*';

    private array $behaviors = [];

    private bool $invalidPlan = false;

    public function succeed(): void
    {
        $this->behaviors = [];
        $this->invalidPlan = false;
    }

    /**
     * Makes planScenes return a plan that violates the domain validation
     * rules (scene duration over the documented bound) so tests can exercise
     * the validation-rejection path inside the plan persister.
     */
    public function scriptInvalidPlan(): void
    {
        $this->invalidPlan = true;
    }

    public function invalidPlanRequested(): bool
    {
        return $this->invalidPlan;
    }

    public function failAuth(?ProviderCapability $capability = null): void
    {
        $this->set(['type' => 'auth'], $capability);
    }

    /**
     * Every call for the capability fails with a provider safety/policy
     * rejection (the error shape image providers return for content policy
     * violations).
     */
    public function failSafety(?ProviderCapability $capability = null): void
    {
        $this->set(['type' => 'safety'], $capability);
    }

    /**
     * The FIRST $times calls for the capability fail with a safety rejection,
     * then calls succeed — scripts "reject, rewrite, recover" flows.
     */
    public function failSafetyTimes(int $times, ?ProviderCapability $capability = null): void
    {
        $this->set(['type' => 'safety_times', 'remaining' => max(0, $times)], $capability);
    }

    public function failRateLimit(?int $retryAfterSeconds = null, ?ProviderCapability $capability = null): void
    {
        $this->set(['type' => 'rate_limit', 'retry_after_seconds' => $retryAfterSeconds], $capability);
    }

    public function failTimeout(?ProviderCapability $capability = null): void
    {
        $this->set(['type' => 'timeout'], $capability);
    }

    public function failMalformed(?ProviderCapability $capability = null): void
    {
        $this->set(['type' => 'malformed'], $capability);
    }

    public function failRequest(int $status = 500, ?ProviderCapability $capability = null): void
    {
        $this->set(['type' => 'request', 'status' => $status], $capability);
    }

    public function reset(): void
    {
        $this->behaviors = [];
        $this->invalidPlan = false;
    }

    public function throwIfFailure(ProviderCapability $capability): void
    {
        $behavior = $this->behaviorFor($capability);

        if ($behavior['type'] === 'safety_times') {
            if ($behavior['remaining'] > 0) {
                $this->behaviors[$capability->value]['remaining'] = $behavior['remaining'] - 1;

                throw new ProviderSafetyRejectionException(
                    'Your request was rejected by the safety system because it appeared to violate the content policy (simulated).',
                    400,
                );
            }

            return;
        }

        match ($behavior['type']) {
            'auth' => throw new ProviderAuthException('The fake provider rejected the API credential (HTTP 401).', 401),
            'safety' => throw new ProviderSafetyRejectionException(
                'Your request was rejected by the safety system because it appeared to violate the content policy (simulated).',
                400,
            ),
            'rate_limit' => throw new ProviderRateLimitException(
                'The fake provider rate limited the request (HTTP 429).',
                $behavior['retry_after_seconds'],
            ),
            'timeout' => throw new ProviderTimeoutException('The fake provider connection timed out before a response arrived.'),
            'malformed' => throw new ProviderRequestException(
                'The fake provider response failed schema validation: missing required field "content" (simulated malformed response).',
            ),
            'request' => throw new ProviderRequestException(
                sprintf('The fake provider returned an unexpected HTTP %d response (simulated).', $behavior['status']),
                (int) $behavior['status'],
            ),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function behaviorFor(ProviderCapability $capability): array
    {
        return $this->behaviors[$capability->value] ?? $this->behaviors[self::DEFAULT] ?? ['type' => 'success'];
    }

    /**
     * @param  array<string, mixed>  $behavior
     */
    private function set(array $behavior, ?ProviderCapability $capability): void
    {
        $this->behaviors[$capability?->value ?? self::DEFAULT] = $behavior;
    }
}
