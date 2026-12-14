<?php

namespace App\Services\LocalAi;

use App\AI\LocalAi\LocalAiClient;
use App\Services\Gpu\GpuResourceManager;

/**
 * Aggregated health of the local AI services (MOSS / VoxCPM2 / ComfyUI) and
 * the GPU lock. Backs the health command and the admin/settings page.
 */
final class LocalAiHealthService
{
    public function __construct(
        private readonly LocalAiClient $client,
        private readonly GpuResourceManager $gpu,
    ) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function snapshot(): array
    {
        return [
            'moss' => $this->service('moss', 'moss'),
            'voxcpm2' => $this->service('voxcpm2', 'voxcpm2'),
            'comfyui' => $this->service('comfyui', 'comfyui'),
            'musetalk' => $this->service('musetalk', 'musetalk'),
            'gpu' => $this->gpu->status(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function service(string $name, string $configKey): array
    {
        $enabled = (bool) config("local_ai.{$configKey}.enabled", true);
        $url = rtrim((string) config("local_ai.{$configKey}.service_url", ''), '/');

        if (! $enabled) {
            return ['enabled' => false, 'available' => false, 'url' => $url, 'info' => 'disabled in configuration', 'details' => []];
        }

        $health = $this->client->health(
            $url,
            (int) config("local_ai.{$configKey}.health_timeout_seconds", 5),
            config("local_ai.{$configKey}.health_path", 'health'),
        );

        return [
            'enabled' => true,
            'available' => $health['available'],
            'url' => $url,
            'info' => $health['info'],
            'details' => $health['details'],
        ];
    }
}
