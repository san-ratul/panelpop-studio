<?php

namespace App\AI\LocalAi;

use App\AI\Support\SecretRedactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;

/**
 * HTTP client for the local AI helper services (MOSS, VoxCPM2, ComfyUI).
 *
 * Local services run on THIS machine, bound to 127.0.0.1. When
 * LOCAL_AI_TOKEN is configured the shared bearer token is sent; otherwise
 * requests go unauthenticated over loopback (never over the network).
 */
final class LocalAiClient
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return array{available: bool, info: string, details: array<string, mixed>}
     */
    public function health(string $serviceUrl, ?int $timeoutSeconds = null, ?string $healthPath = null): array
    {
        $path = ltrim($healthPath ?? 'health', '/');

        try {
            $response = $this->pending($serviceUrl, $timeoutSeconds ?? $this->healthTimeout())
                ->acceptJson()
                ->get($path);
        } catch (ConnectionException $exception) {
            return [
                'available' => false,
                'info' => $this->sanitize('The local AI service is not reachable: '.$exception->getMessage()),
                'details' => [],
            ];
        }

        if (! $response->successful()) {
            return [
                'available' => false,
                'info' => $this->sanitize(sprintf('The local AI service returned HTTP %d.', $response->status())),
                'details' => [],
            ];
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            $payload = ['status' => 'ok'];
        }

        return [
            'available' => true,
            'info' => is_string($payload['status'] ?? null) ? $payload['status'] : 'ok',
            'details' => is_array($payload) ? $payload : [],
        ];
    }

    public function postJson(string $serviceUrl, string $path, array $body, ?int $timeoutSeconds = null): Response
    {
        try {
            return $this->pending($serviceUrl, $timeoutSeconds ?? $this->timeout())
                ->acceptJson()
                ->post($path, $body);
        } catch (ConnectionException $exception) {
            throw LocalAiException::unreachable(
                $this->sanitize('The local AI service did not answer in time: '.$exception->getMessage()),
            );
        }
    }

    public function getJson(string $serviceUrl, string $path, ?int $timeoutSeconds = null): Response
    {
        try {
            return $this->pending($serviceUrl, $timeoutSeconds ?? $this->timeout())
                ->acceptJson()
                ->get($path);
        } catch (ConnectionException $exception) {
            throw LocalAiException::unreachable(
                $this->sanitize('The local AI service did not answer in time: '.$exception->getMessage()),
            );
        }
    }

    public function getFile(string $serviceUrl, string $path, ?int $timeoutSeconds = null): Response
    {
        try {
            return $this->pending($serviceUrl, $timeoutSeconds ?? $this->timeout())->get($path);
        } catch (ConnectionException $exception) {
            throw LocalAiException::unreachable(
                $this->sanitize('The local AI service did not answer in time: '.$exception->getMessage()),
            );
        }
    }

    private function pending(string $serviceUrl, ?int $timeoutSeconds): PendingRequest
    {
        $token = config('local_ai.http.token');

        $client = $this->http->baseUrl(rtrim($serviceUrl, '/'))
            ->when(is_string($token) && $token !== '', fn (PendingRequest $request) => $request->withToken($token))
            ->timeout($timeoutSeconds > 0 ? $timeoutSeconds : $this->timeout());

        $client->beforeSending(function (Request $request): void {
            $this->logger->debug('Local AI HTTP request.', [
                'method' => $request->method(),
                'url' => $request->url(),
            ]);
        });

        return $client;
    }

    private function timeout(): int
    {
        return max(5, (int) config('local_ai.http.timeout_seconds', 600));
    }

    private function healthTimeout(): int
    {
        return max(1, (int) config('local_ai.http.health_timeout_seconds', 5));
    }

    private function sanitize(string $message): string
    {
        return mb_substr(SecretRedactor::message($message), 0, 500);
    }
}
