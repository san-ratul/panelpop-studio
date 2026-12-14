<?php

namespace App\AI\Providers\LocalAi;

use App\AI\Cost\CostEstimator;
use App\Enums\ProviderCapability;

/**
 * Explicit local-generation cost policy (LOCAL COST POLICY): local GPU
 * inference is infrastructure, not an API bill. Every local provider call
 * records a $0.000000 provider cost (CostType::Estimate, method
 * 'local_zero_cost') so the ledger keeps tracking the call itself without
 * ever treating local GPU time as cloud spend or charging credits for it.
 */
final class LocalAiCostEstimator implements CostEstimator
{
    public function estimate(ProviderCapability $capability, string $provider, ?string $model, mixed $input = null): ?float
    {
        return 0.0;
    }
}
