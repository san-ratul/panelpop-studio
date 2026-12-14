<?php

namespace App\Services\Gpu;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Psr\Log\LoggerInterface;

/**
 * GPU resource manager for the single-GPU workstation (RTX 4070, 12 GB
 * VRAM): serializes app-initiated GPU-heavy inference across the local
 * providers so MOSS, Wan 2.2 and VoxCPM2 never run simultaneously.
 *
 * The lock is a Laravel cache lock (database cache store): it survives
 * multiple queue workers and auto-expires (TTL) so a crashed worker can
 * never leave a permanently stuck lock. Non-GPU work (text generation,
 * file I/O, FFmpeg mux on CPU) never acquires it.
 *
 * LIFECYCLE GUARANTEE: run() releases the lock in an unconditional
 * finally block — every outcome (success, provider exception, OOM,
 * validation failure, storage failure) frees the GPU. The TTL is the
 * bounded lease for outcomes where cleanup itself is impossible (worker
 * killed mid-run): the lock expires on its own and the next job can
 * recover. Release is token-bound (Laravel locks refuse release from a
 * different owner) so a retried job can never release another job's lock.
 *
 * Lock state ≠ VRAM state: a released lock only means "no job holds the
 * GPU lease". Cached model memory may still be allocated by a helper
 * service — actual VRAM is reported by each service's /health
 * (vram_allocated_mb), never inferred from the lock.
 *
 * Usage inside a queue job or provider call:
 *   $manager->run('moss', function () { ... });          // waits up to
 *                                                        // wait_seconds
 *   $manager->tryRun('moss', fn () => ..., $wait);       // false if busy
 */
final class GpuResourceManager
{
    public const LOCK_KEY = 'local-ai:gpu-inference';

    /** Owner hint (status only — the real exclusion is the cache lock).
     * Structured payload: {owner, task, started_at}. */
    public const OWNER_KEY = 'local-ai:gpu-inference-owner';

    /** Last finished generation on the GPU (success or failure). */
    public const LAST_RESULT_KEY = 'local-ai:gpu-inference-last-result';

    /** Recent lifecycle events (stale recoveries, failed releases). */
    public const EVENTS_KEY = 'local-ai:gpu-inference-events';

    private const EVENT_LIMIT = 10;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Whether GPU inference is currently serialized by this manager.
     */
    public function enabled(): bool
    {
        return (bool) config('local_ai.gpu_lock.enabled', true);
    }

    /**
     * Runs the callback while holding the GPU lock, waiting up to
     * wait_seconds for a concurrent GPU job to finish. The lock is held for
     * ttl_seconds at most (the lock expires even if the worker dies).
     *
     * The lock is ALWAYS released in the finally block — every callback
     * outcome (success, exception, timeout kill aside) frees the GPU for
     * the next job.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @param  string|null  $task  Human-readable task label (health output).
     * @return TReturn
     */
    public function run(string $owner, callable $callback, ?string $task = null): mixed
    {
        return $this->acquireFor($owner, $callback, $this->waitSeconds(), $task);
    }

    /**
     * Same as run() but waits at most $waitSeconds and returns null (without
     * running the callback) when the GPU is still busy after that window.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @param  string|null  $task  Human-readable task label (health output).
     * @return TReturn|null
     */
    public function tryRun(string $owner, callable $callback, ?int $waitSeconds = null, ?string $task = null): mixed
    {
        try {
            return $this->acquireFor($owner, $callback, $waitSeconds ?? 0, $task);
        } catch (GpuBusyException) {
            return null;
        }
    }

    /**
     * Descriptive status for the health dashboard: lock availability
     * (owner, task, duration), the last finished generation (success or
     * failure with reason) and recent stale-recovery events. GPU lock
     * availability and actual VRAM usage are separate concerns — the
     * services report their own VRAM.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $ownerDetails = $this->ownerDetails();

        return [
            'enabled' => $this->enabled(),
            'lock_key' => self::LOCK_KEY,
            'locked' => $this->isLocked(),
            'owner' => $this->owner(),
            'owner_details' => $ownerDetails,
            'lock_duration_seconds' => $ownerDetails !== null
                ? max(0, time() - (int) ($ownerDetails['started_at'] ?? time()))
                : null,
            'last_result' => $this->lastResult(),
            'recovery_events' => $this->events(),
            'ttl_seconds' => max(60, (int) config('local_ai.gpu_lock.ttl_seconds', 1800)),
            'wait_seconds' => max(5, (int) config('local_ai.gpu_lock.wait_seconds', 3600)),
        ];
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn|null
     */
    private function acquireFor(string $owner, callable $callback, int $waitSeconds, ?string $task = null): mixed
    {
        if (! $this->enabled()) {
            return $callback();
        }

        $lock = Cache::lock(self::LOCK_KEY, $this->ttlSeconds());
        $staleOwnerCleared = false;

        try {
            $acquired = $waitSeconds > 0 ? $lock->block($waitSeconds) : $lock->get();
        } catch (LockTimeoutException) {
            throw new GpuBusyException(sprintf(
                'The GPU is busy with another local AI job ("%s") and did not become free within %d seconds. Wait and try again, or stop the other job.',
                $this->owner() ?? 'unknown',
                $waitSeconds,
            ));
        }

        if (! $acquired) {
            return null;
        }

        // A crashed worker can leave the OWNER marker behind after the lock
        // itself expired (bounded lease): the marker is status only — clear
        // it and record the recovery.
        if (Cache::has(self::OWNER_KEY)) {
            $staleOwnerCleared = true;
            $this->recordEvent('stale_owner_recovered', sprintf(
                'owner "%s" was still reported while the lock was free (expired lease recovered for "%s")',
                $this->owner() ?? 'unknown',
                $owner,
            ));
        }

        $startedAt = time();
        $taskLabel = $task ?? $owner;

        Cache::put(self::OWNER_KEY, [
            'owner' => $owner,
            'task' => $taskLabel,
            'started_at' => $startedAt,
        ], $this->ttlSeconds());

        $this->logger->info('GPU inference lock acquired.', ['owner' => $owner, 'task' => $taskLabel]);

        $started = microtime(true);
        $outcome = 'success';
        $reason = null;

        try {
            return $callback();
        } catch (\Throwable $exception) {
            $outcome = 'failed';
            $reason = mb_substr($exception::class.': '.$exception->getMessage(), 0, 300);

            throw $exception;
        } finally {
            $durationMs = (int) round((microtime(true) - $started) * 1000);

            $this->recordLastResult($owner, $taskLabel, $outcome, $reason, $durationMs);

            if ($staleOwnerCleared) {
                $this->recordEvent('job_after_stale_recovery', sprintf('"%s" completed %s after stale-owner recovery', $owner, $outcome));
            }

            Cache::forget(self::OWNER_KEY);

            try {
                $lock->release();
                $this->logger->info('GPU inference lock released.', ['owner' => $owner, 'outcome' => $outcome]);
            } catch (\Throwable $exception) {
                // The lock may have expired mid-run; the TTL guarantees it
                // cannot wedge permanently. Losing the release is harmless
                // as long as the ttl is above the longest inference run.
                $this->recordEvent('lock_release_failed', sprintf(
                    '"%s" finished %s but the release failed (lease expired?); the TTL will recover the lock. Error: %s',
                    $owner,
                    $outcome,
                    $exception->getMessage(),
                ));
                $this->logger->warning('GPU inference lock release failed (lock may have expired).', [
                    'owner' => $owner,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array{owner: string, task: string, started_at: int}|null
     */
    private function ownerDetails(): ?array
    {
        $payload = Cache::get(self::OWNER_KEY);

        if (is_array($payload) && isset($payload['owner'])) {
            return [
                'owner' => (string) $payload['owner'],
                'task' => (string) ($payload['task'] ?? $payload['owner']),
                'started_at' => (int) ($payload['started_at'] ?? time()),
            ];
        }

        // Legacy plain-string owner marker.
        if (is_string($payload) && $payload !== '') {
            return ['owner' => $payload, 'task' => $payload, 'started_at' => time()];
        }

        return null;
    }

    private function owner(): ?string
    {
        $details = $this->ownerDetails();

        return $details !== null ? $details['owner'] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastResult(): ?array
    {
        $payload = Cache::get(self::LAST_RESULT_KEY);

        return is_array($payload) ? $payload : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function events(): array
    {
        $payload = Cache::get(self::EVENTS_KEY);

        return is_array($payload) ? array_values($payload) : [];
    }

    private function recordLastResult(string $owner, string $task, string $outcome, ?string $reason, int $durationMs): void
    {
        Cache::put(self::LAST_RESULT_KEY, [
            'owner' => $owner,
            'task' => $task,
            'outcome' => $outcome,
            'reason' => $reason,
            'duration_ms' => $durationMs,
            'finished_at' => now()->toIso8601String(),
        ], 86400);
    }

    private function recordEvent(string $event, string $detail): void
    {
        $events = $this->events();
        $events[] = [
            'event' => $event,
            'detail' => mb_substr($detail, 0, 300),
            'at' => now()->toIso8601String(),
        ];

        Cache::put(self::EVENTS_KEY, array_slice($events, -self::EVENT_LIMIT), 86400);
    }

    private function ttlSeconds(): int
    {
        return max(60, (int) config('local_ai.gpu_lock.ttl_seconds', 1800));
    }

    private function waitSeconds(): int
    {
        return max(5, (int) config('local_ai.gpu_lock.wait_seconds', 3600));
    }

    private function isLocked(): bool
    {
        return Cache::has(self::OWNER_KEY);
    }
}
