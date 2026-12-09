<?php

namespace App\AI\Support;

/**
 * Normalized view over the VERIFIED per-provider video-model catalogs in
 * config/ai.php (runway: credits/s at $0.01/credit; replicate: USD/s per
 * resolution). Single source for UI cost estimates and pipeline pre-flight
 * math so the frontend never hardcodes rates.
 *
 * Every rate here was verified against the vendor's official pricing page
 * (runway 2026-10-31; replicate 2026-11-01) — see .docs/VIDEO_GENERATION_AI.md.
 * An unknown model simply has no rate (never guessed).
 */
final class VideoModelCatalog
{
    /**
     * Model id → estimated USD per second of generated clip, priced at the
     * catalog's default resolution for that model.
     *
     * @return array<string, float>
     */
    public static function usdPerSecondMap(): array
    {
        $rates = [];

        foreach (self::catalog() as $model => $meta) {
            $rate = self::usdPerSecondFor((string) $model);

            if ($rate !== null) {
                $rates[(string) $model] = $rate;
            }
        }

        return $rates;
    }

    /**
     * USD per clip second for a model at the given resolution. Resolution
     * resolution order: an explicit resolution present in the model's
     * verified tier map → the model's default resolution → the legacy
     * single-rate field. Unknown models/resolutions return null (never
     * guessed).
     */
    public static function usdPerSecondFor(?string $model, ?string $resolution = null): ?float
    {
        $meta = self::catalog()[$model ?? ''] ?? null;

        if (! is_array($meta)) {
            return null;
        }

        $tiers = is_array($meta['resolutions'] ?? null) ? $meta['resolutions'] : [];

        if ($resolution !== null && isset($tiers[$resolution]) && is_numeric($tiers[$resolution])) {
            return (float) $tiers[$resolution];
        }

        $defaultResolution = $meta['default_resolution'] ?? null;

        if (is_string($defaultResolution) && isset($tiers[$defaultResolution]) && is_numeric($tiers[$defaultResolution])) {
            return (float) $tiers[$defaultResolution];
        }

        return is_numeric($meta['usd_per_second'] ?? null) && (float) $meta['usd_per_second'] > 0
            ? (float) $meta['usd_per_second']
            : null;
    }

    /**
     * The model's selectable resolution tiers (resolution label → USD/s),
     * or null when the model is priced as a single resolution.
     *
     * @return array<string, float>|null
     */
    public static function resolutionsFor(?string $model): ?array
    {
        $meta = self::catalog()[$model ?? ''] ?? null;

        if (! is_array($meta) || ! is_array($meta['resolutions'] ?? null)) {
            return null;
        }

        $tiers = array_filter($meta['resolutions'], is_numeric(...));

        return $tiers === [] ? null : $tiers;
    }

    /**
     * The resolution used when nothing is configured for the model (the
     * verified catalog default), or null for single-rate models.
     */
    public static function defaultResolutionFor(?string $model): ?string
    {
        $meta = self::catalog()[$model ?? ''] ?? null;

        if (! is_array($meta)) {
            return null;
        }

        $explicit = $meta['default_resolution'] ?? $meta['resolution'] ?? null;

        return is_string($explicit) && $explicit !== '' ? $explicit : null;
    }

    /**
     * Whether the model id exists in ANY configured provider catalog (the
     * merged view). Provider mismatch (a Runway model id selected while the
     * Replicate provider is configured) is refused at runtime by the
     * adapter with an actionable message listing that provider's models.
     */
    public static function isValidModel(?string $model): bool
    {
        return $model !== null && array_key_exists($model, self::catalog());
    }

    /**
     * The provider's own catalog default (`ai.{provider}.default_model`).
     * Returns null for a slug without a default (unknown/unconfigured
     * provider) — never guessed.
     */
    public static function defaultModelFor(?string $providerSlug): ?string
    {
        if ($providerSlug === null || $providerSlug === '') {
            return null;
        }

        $default = config("ai.{$providerSlug}.default_model");

        return is_string($default) && trim($default) !== '' ? trim($default) : null;
    }

    /**
     * The product's documented primary default (Replicate's catalog
     * default) — used when no video provider slug can be determined.
     */
    public static function primaryDefaultModel(): string
    {
        return (string) config('ai.replicate.default_model');
    }

    /**
     * Select options for the video settings UI, sorted with the configured
     * primary default first: label, provider, and the verified USD/s rate
     * (single source of truth — the frontend never hardcodes rates). Models
     * with resolution tiers also expose their tier map + default.
     *
     * @return list<array{value: string, label: string, provider: string, usd_per_second: ?float, resolutions: ?array<string, float>, default_resolution: ?string}>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::catalog() as $model => $meta) {
            $usdPerSecond = self::usdPerSecondFor((string) $model);

            $options[] = [
                'value' => (string) $model,
                'label' => ($meta['label'] ?? (string) $model),
                'provider' => (string) ($meta['provider'] ?? 'unknown'),
                'usd_per_second' => $usdPerSecond !== null ? round($usdPerSecond, 4) : null,
                'resolutions' => self::resolutionsFor((string) $model),
                'default_resolution' => self::defaultResolutionFor((string) $model),
            ];
        }

        $primary = self::primaryDefaultModel();

        usort($options, function (array $a, array $b) use ($primary): int {
            $aPrimary = $a['value'] === $primary ? 0 : 1;
            $bPrimary = $b['value'] === $primary ? 0 : 1;

            return $aPrimary <=> $bPrimary
                ?: strcmp($a['provider'], $b['provider'])
                ?: strcmp($a['label'], $b['label']);
        });

        return $options;
    }

    /**
     * USD cost estimate for N clips of `model` at the given per-clip seconds,
     * priced at the given resolution (or the model's default). Returns null
     * when the model has no verified rate.
     */
    public static function estimateUsd(?string $model, float $perClipSeconds, int $clipCount, ?string $resolution = null): ?float
    {
        $rate = self::usdPerSecondFor($model, $resolution);

        if ($rate === null) {
            return null;
        }

        return round($rate * max(0.0, $perClipSeconds) * max(1, $clipCount), 4);
    }

    /**
     * The model's longest supported clip length in seconds (conservative
     * launch-estimate bound), or null when the catalog does not list
     * durations for the model.
     */
    public static function maxDurationFor(?string $model): ?int
    {
        $durations = self::durationsFor($model);

        return $durations === null ? null : max($durations);
    }

    /**
     * The model's supported clip lengths in seconds (normalized list<int>),
     * or null when the catalog does not list them.
     *
     * @return list<int>|null
     */
    public static function durationsFor(?string $model): ?array
    {
        $durations = self::catalog()[$model ?? '']['durations'] ?? null;

        return is_array($durations) && $durations !== [] ? $durations : null;
    }

    /**
     * Merged, normalized catalog across configured providers:
     * label, audio capability, supported durations, the default-resolution
     * USD/s rate, and — where the model has them — the per-resolution tier
     * map + default (product quality floor: only tiers the catalog lists
     * are ever selectable).
     *
     * @return array<string, array{label?: string, audio?: bool, durations?: list<int>, usd_per_second?: float, resolutions?: array<string, float>, default_resolution?: string, provider: string}>
     */
    public static function catalog(): array
    {
        $merged = [];

        foreach ((array) config('ai.runway.models', []) as $model => $meta) {
            if (! is_array($meta)) {
                continue;
            }

            $creditsPerSecond = is_numeric($meta['rates_credits_per_second'] ?? null)
                ? (float) $meta['rates_credits_per_second']
                : null;

            $merged[(string) $model] = [
                'provider' => 'runway',
                'label' => is_string($meta['label'] ?? null) ? $meta['label'] : null,
                'audio' => ($meta['audio'] ?? false) === true,
                'durations' => self::durations($meta),
                'usd_per_second' => $creditsPerSecond !== null ? $creditsPerSecond / 100.0 : null,
            ];
        }

        foreach ((array) config('ai.replicate.models', []) as $model => $meta) {
            if (! is_array($meta)) {
                continue;
            }

            $tiers = [];
            $defaultResolution = null;

            if (is_array($meta['resolutions'] ?? null)) {
                foreach ($meta['resolutions'] as $resolution => $rate) {
                    if (is_string($resolution) && $resolution !== '' && is_numeric($rate)) {
                        $tiers[$resolution] = (float) $rate;
                    }
                }
            }

            if (is_string($meta['default_resolution'] ?? null) && $meta['default_resolution'] !== '') {
                $defaultResolution = $meta['default_resolution'];
            } elseif (is_string($meta['resolution'] ?? null) && $meta['resolution'] !== '') {
                $defaultResolution = $meta['resolution'];
            }

            $merged[(string) $model] = [
                'provider' => 'replicate',
                'label' => is_string($meta['label'] ?? null) ? $meta['label'] : null,
                'audio' => ($meta['audio'] ?? false) === true,
                'durations' => self::durations($meta),
                'usd_per_second' => is_numeric($meta['default_usd_per_second'] ?? null)
                    ? (float) $meta['default_usd_per_second']
                    : null,
                'resolutions' => $tiers !== [] ? $tiers : null,
                'default_resolution' => $defaultResolution,
            ];
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return list<int>|null
     */
    private static function durations(array $meta): ?array
    {
        $durations = $meta['durations'] ?? null;

        if (! is_array($durations) || $durations === []) {
            return null;
        }

        return array_values(array_map(intval(...), array_filter($durations, is_numeric(...))));
    }
}
