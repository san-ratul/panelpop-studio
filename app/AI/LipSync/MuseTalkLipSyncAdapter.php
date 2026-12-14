<?php

namespace App\AI\LipSync;

use App\AI\LocalAi\LocalAiClient;
use App\AI\Support\SecretRedactor;

/**
 * MuseTalk lip-sync adapter through the local helper service
 * (local_ai/musetalk_service.py).
 *
 * MODEL STATUS (verified 2026-12-10): MuseTalk is NOT installed on this
 * machine — the adapter is COMPLETE (service protocol, validation, error
 * handling, scene integration) but real inference requires installing
 * MuseTalk first (Windows + CUDA; see .docs/LOCAL_AI_SETUP.md § MuseTalk
 * lip sync). Until then the health check reports unavailable and the
 * integration surfaces an actionable message instead of pretending.
 */
final class MuseTalkLipSyncAdapter implements LipSyncProvider
{
    public function __construct(
        private readonly LocalAiClient $local,
    ) {}

    public function health(): array
    {
        if (! (bool) config('local_ai.musetalk.enabled', false)) {
            return [
                'available' => false,
                'info' => 'MuseTalk lip sync is not enabled. Install MuseTalk (see .docs/LOCAL_AI_SETUP.md), then set MUSE_TALK_ENABLED=true and start local_ai/musetalk_service.py.',
            ];
        }

        return $this->local->health(
            rtrim((string) config('local_ai.musetalk.service_url', 'http://127.0.0.1:7903'), '/'),
            (int) config('local_ai.musetalk.health_timeout_seconds', 5),
            'health',
        );
    }

    public function process(string $videoDisk, string $videoPath, string $audioDisk, string $audioPath): array
    {
        $health = $this->health();

        if (! $health['available']) {
            throw new \RuntimeException('Lip sync is unavailable: '.$health['info']);
        }

        $serviceUrl = rtrim((string) config('local_ai.musetalk.service_url', 'http://127.0.0.1:7903'), '/');

        $response = $this->local->postJson($serviceUrl, 'process', [
            'video_disk' => $videoDisk,
            'video_path' => $videoPath,
            'audio_disk' => $audioDisk,
            'audio_path' => $audioPath,
        ], (int) config('local_ai.musetalk.timeout_seconds', 600));

        if (! $response->successful()) {
            $message = is_string($response->json('error')) ? $response->json('error') : sprintf('HTTP %d', $response->status());

            throw new \RuntimeException('Lip sync processing failed: '.mb_substr(SecretRedactor::message($message), 0, 400));
        }

        $file = $response->json('file');

        if (! is_string($file) || $file === '') {
            throw new \RuntimeException('The lip sync service returned no output file.');
        }

        $bytesResponse = $this->local->getFile($serviceUrl, 'file/'.rawurlencode($file));

        if (! $bytesResponse->successful()) {
            throw new \RuntimeException('The lip-synced video could not be downloaded from the service.');
        }

        $bytes = $bytesResponse->body();

        if (! is_string($bytes) || $bytes === '' || ! str_contains(substr($bytes, 4, 4), 'ftyp')) {
            throw new \RuntimeException('The lip-sync service returned data that is not an MP4 stream.');
        }

        return ['bytes' => $bytes, 'mime' => 'video/mp4'];
    }
}
