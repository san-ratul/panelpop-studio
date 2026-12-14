<?php

namespace App\Http\Controllers\Support;

use App\AI\ProviderManager;
use App\AI\ProviderRegistry;
use App\Enums\ProviderCapability;
use App\Models\Project;
use App\Models\Video;

/**
 * Presents the provider/model that will generate each capability for a
 * project (or the project a video belongs to) through the standard
 * precedence (project override → default settings → env), for
 * provider-visibility badges in the UI. Never throws — an unconfigured
 * stage is reported as null.
 */
final class GenerationProviderPresenter
{
    /**
     * @param  list<ProviderCapability>  $capabilities
     * @return array<string, ?array{provider: string, model: ?string, label: string, local: bool}>
     */
    public static function present(Video|Project $owner, array $capabilities): array
    {
        $manager = app(ProviderManager::class);
        $registry = app(ProviderRegistry::class);

        $project = $owner instanceof Project ? $owner : $owner->project;

        $providers = [];

        foreach ($capabilities as $capability) {
            try {
                $slug = $manager->configuredProviderSlug($capability, $project);

                if ($slug === null) {
                    $providers[$capability->value] = null;

                    continue;
                }

                $definition = $registry->definition($slug) ?? [];
                $isLocal = (bool) ($definition['local'] ?? false);

                // Model: resolved through the same precedence as generation
                // (saved settings row → env default). A missing credential
                // still shows the provider/model — generation itself will
                // surface the actionable error.
                $model = null;

                try {
                    $resolved = $manager->resolveExplicit($slug, $capability, $project);
                    $model = $resolved->model;
                } catch (\Throwable) {
                    $model = null;
                }

                if ($isLocal) {
                    // Local providers always report their own model id — a
                    // capability env default (a cloud model name) must never
                    // leak into local metadata.
                    $model = self::localModelFallback($slug) ?? $model;
                }

                $providers[$capability->value] = [
                    'provider' => $slug,
                    'model' => $model,
                    'label' => $registry->label($slug),
                    'local' => $isLocal,
                ];
            } catch (\Throwable) {
                $providers[$capability->value] = null;
            }
        }

        return $providers;
    }

    private static function localModelFallback(string $slug): ?string
    {
        return match ($slug) {
            'moss' => 'MOSS-Image-SFT',
            'comfyui' => (string) config('local_ai.comfyui.models.diffusion'),
            'voxcpm2' => 'openbmb/VoxCPM2',
            default => null,
        };
    }
}
