<?php

namespace Tests\Unit;

use App\AI\Support\VideoModelCatalog;
use Tests\TestCase;

/**
 * The merged video-model catalog view (config ai.runway.models +
 * ai.replicate.models): per-resolution tier pricing at or above the product
 * quality floor, default-resolution rates, and supported clip lengths.
 * Unknown models/resolutions yield null — nothing is guessed.
 */
class VideoModelCatalogTest extends TestCase
{
    public function test_default_resolution_rates_come_from_the_catalog(): void
    {
        // hailuo-02: 768p tier is the catalog default → $0.045/s.
        $this->assertSame(0.045, VideoModelCatalog::usdPerSecondFor('minimax/hailuo-02'));

        // seedance-1-pro (no tier map): legacy single rate.
        $this->assertSame(0.06, VideoModelCatalog::usdPerSecondFor('bytedance/seedance-1-pro'));

        // Runway credits/s ÷ 100 → veo3.1_fast = $0.15/s.
        $this->assertSame(0.15, VideoModelCatalog::usdPerSecondFor('veo3.1_fast'));
    }

    public function test_explicit_resolution_tiers_are_priced_per_tier(): void
    {
        $this->assertSame(0.045, VideoModelCatalog::usdPerSecondFor('minimax/hailuo-02', '768p'));
        $this->assertSame(0.08, VideoModelCatalog::usdPerSecondFor('minimax/hailuo-02', '1080p'));
    }

    public function test_unknown_tier_falls_back_to_the_model_default(): void
    {
        // Sub-floor tiers are absent from the catalog by the quality floor —
        // a stale stored setting must fall back, never invent a rate.
        $this->assertSame(0.045, VideoModelCatalog::usdPerSecondFor('minimax/hailuo-02', '512p'));
    }

    public function test_unknown_models_yield_no_rate(): void
    {
        $this->assertNull(VideoModelCatalog::usdPerSecondFor('someone/unknown'));
        $this->assertNull(VideoModelCatalog::usdPerSecondFor(null));
    }

    public function test_tier_maps_and_defaults_expose_selectable_resolutions(): void
    {
        $this->assertSame(
            ['768p' => 0.045, '1080p' => 0.08],
            VideoModelCatalog::resolutionsFor('minimax/hailuo-02'),
        );
        $this->assertSame('768p', VideoModelCatalog::defaultResolutionFor('minimax/hailuo-02'));

        // Single-resolution models: no tier map, but a catalog default.
        $this->assertNull(VideoModelCatalog::resolutionsFor('bytedance/seedance-1-pro'));
        $this->assertSame('720p', VideoModelCatalog::defaultResolutionFor('bytedance/seedance-1-pro'));

        // Runway models declare no resolution label at all.
        $this->assertNull(VideoModelCatalog::resolutionsFor('veo3.1_fast'));
        $this->assertNull(VideoModelCatalog::defaultResolutionFor('veo3.1_fast'));
    }

    public function test_durations_expose_supported_clip_lengths(): void
    {
        $this->assertSame([6], VideoModelCatalog::durationsFor('minimax/hailuo-02'));
        $this->assertSame(6, VideoModelCatalog::maxDurationFor('minimax/hailuo-02'));
        $this->assertSame([5], VideoModelCatalog::durationsFor('bytedance/seedance-1-pro'));
        $this->assertNull(VideoModelCatalog::durationsFor('someone/unknown'));
    }

    public function test_estimate_usd_prices_n_clips_at_the_requested_tier(): void
    {
        // 10 clips × 6 s at the default 768p tier: 10 × 6 × 0.045 = $2.70.
        $this->assertEqualsWithDelta(2.7, VideoModelCatalog::estimateUsd('minimax/hailuo-02', 6.0, 10), 1e-9);

        // Same clips at 1080p: 10 × 6 × 0.08 = $4.80.
        $this->assertEqualsWithDelta(4.8, VideoModelCatalog::estimateUsd('minimax/hailuo-02', 6.0, 10, '1080p'), 1e-9);

        $this->assertNull(VideoModelCatalog::estimateUsd('someone/unknown', 6.0, 10));
    }

    public function test_options_carry_resolution_tiers_for_the_ui(): void
    {
        $options = VideoModelCatalog::options();

        $byModel = array_column($options, null, 'value');

        $hailuo = $byModel['minimax/hailuo-02'] ?? null;

        $this->assertNotNull($hailuo);
        $this->assertSame(0.045, $hailuo['usd_per_second']);
        $this->assertSame(['768p' => 0.045, '1080p' => 0.08], $hailuo['resolutions']);
        $this->assertSame('768p', $hailuo['default_resolution']);
        $this->assertSame('replicate', $hailuo['provider']);

        $seedance = $byModel['bytedance/seedance-1-pro'] ?? null;

        $this->assertNotNull($seedance);
        $this->assertNull($seedance['resolutions']);
        $this->assertSame('720p', $seedance['default_resolution']);
    }
}
