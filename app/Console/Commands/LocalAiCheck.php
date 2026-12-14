<?php

namespace App\Console\Commands;

use App\Services\LocalAi\LocalAiHealthService;
use Illuminate\Console\Command;

class LocalAiCheck extends Command
{
    protected $signature = 'localai:check';

    protected $description = 'Report local AI service health (MOSS, VoxCPM2, ComfyUI) and the GPU lock status';

    public function handle(LocalAiHealthService $health): int
    {
        $snapshot = $health->snapshot();

        $rows = [];

        foreach (['moss', 'voxcpm2', 'comfyui', 'musetalk'] as $service) {
            $entry = $snapshot[$service];

            $rows[] = [
                $service,
                $entry['enabled'] ? 'enabled' : 'disabled',
                $entry['available'] ? 'healthy' : 'unreachable',
                $entry['url'],
            ];
        }

        $this->table(['service', 'config', 'status', 'url'], $rows);

        $gpu = $snapshot['gpu'];

        $this->line(sprintf(
            'GPU lock: %s | owner: %s | task: %s | held %ds | ttl %ds | wait %ds',
            $gpu['enabled'] ? ($gpu['locked'] ? 'LOCKED' : 'free') : 'disabled',
            $gpu['owner'] ?? '-',
            $gpu['owner_details']['task'] ?? '-',
            $gpu['lock_duration_seconds'] ?? 0,
            $gpu['ttl_seconds'],
            $gpu['wait_seconds'],
        ));

        $last = $gpu['last_result'] ?? null;

        if (is_array($last)) {
            $this->line(sprintf(
                'GPU last job: %s | %s | %s | %d ms',
                $last['task'] ?? $last['owner'],
                $last['outcome'],
                $last['reason'] ?? 'ok',
                $last['duration_ms'] ?? 0,
            ));
        }

        foreach ($gpu['recovery_events'] ?? [] as $event) {
            $this->line('GPU event: '.$event['event'].' — '.$event['detail']);
        }

        foreach (['moss', 'voxcpm2', 'comfyui'] as $service) {
            $details = $snapshot[$service]['details'];

            if ($details !== []) {
                $this->line($service.': '.json_encode($details));
            }
        }

        return self::SUCCESS;
    }
}
