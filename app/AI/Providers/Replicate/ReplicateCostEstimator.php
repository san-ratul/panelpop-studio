<?php

namespace App\AI\Providers\Replicate;

use App\AI\Cost\CostEstimator;
use App\AI\Support\VideoModelCatalog;
use App\Enums\ProviderCapability;

/**
 * Pre-call cost estimates for Replicate AI scene video, TTS and budget
 * images, computed from the VERIFIED rates in config/ai.php (official
 * Replicate model/billing pages, verified 2026-11-01):
 *
 * - Video: per-second output pricing per model at the requested resolution
 *   tier (else the catalog's default resolution — e.g. wan-2.5-i2v-fast 720p
 *   $0.068/s; veo-3-fast $0.15/s with audio, $0.10/s without — audio-on is
 *   the catalog default).
 * - TTS (minimax/speech-02-turbo): "$0.06 per thousand input tokens"
 *   (~16,666 tokens for $1, metric token_input_count). Tokens are estimated
 *   1:1 from input characters for the pre-call ceiling; the exact charge is
 *   provider-side and the ledger row is labeled estimate.
 * - Image: verified flat price per generated image
 *   (ai.replicate.image.price_per_image) — null until the verification run
 *   pins the rate.
 *
 * Unknown model → unknown estimate (never guessed).
 */
final class ReplicateCostEstimator implements CostEstimator
{
    public function estimate(ProviderCapability $capability, string $provider, ?string $model, mixed $input = null): ?float
    {
        if ($provider !== 'replicate') {
            return null;
        }

        return match ($capability) {
            ProviderCapability::Video => $this->videoEstimate($model, $input),
            ProviderCapability::Tts => $this->ttsEstimate($input),
            ProviderCapability::Image => $this->imageEstimate(),
            default => null,
        };
    }

    /**
     * Budget image tier: verified FLAT price per generated image
     * (ai.replicate.image.price_per_image). Unpriced (verification run not
     * done yet) → unknown estimate, never guessed.
     */
    private function imageEstimate(): ?float
    {
        $price = config('ai.replicate.image.price_per_image');

        if (! is_numeric($price) || (float) $price <= 0) {
            return null;
        }

        return round(max(0.000001, (float) $price), 6);
    }

    private function videoEstimate(?string $model, mixed $input): ?float
    {
        if (! is_array($input) || ($input['kind'] ?? null) !== 'scene_video') {
            return null;
        }

        $seconds = $input['seconds'] ?? null;

        if (! is_numeric($seconds) || (int) $seconds < 1) {
            return null;
        }

        // Resolution-aware verified rate: the requested tier when the model
        // lists one, else the model's default resolution / legacy rate.
        $resolution = ($input['resolution'] ?? null);
        $rate = VideoModelCatalog::usdPerSecondFor(
            is_string($model) ? $model : null,
            is_string($resolution) && $resolution !== '' ? $resolution : null,
        );

        if ($rate === null) {
            return null;
        }

        return round(max(0.01, $rate * (float) $seconds), 6);
    }

    private function ttsEstimate(mixed $input): ?float
    {
        if (! is_array($input) || ($input['kind'] ?? null) !== 'tts') {
            return null;
        }

        $chars = $input['text_chars'] ?? null;

        if (! is_numeric($chars) || (int) $chars < 1) {
            return null;
        }

        $perThousand = config('ai.replicate.tts.price_per_1k_tokens');

        if (! is_numeric($perThousand) || (float) $perThousand <= 0) {
            return null;
        }

        return round(max(0.01, ((int) $chars / 1000) * (float) $perThousand), 6);
    }
}
