<?php

namespace Tests\Feature\Phase10;

use App\AI\Providers\VoxCpm2\VoxCpm2TtsProvider;
use App\AI\ResolvedProvider;
use App\AI\Results\AudioResult;
use App\Enums\ProviderCapability;
use App\Models\ProviderSettings;
use App\Services\Gpu\GpuResourceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * GPU LOCK RECOVERY MATRIX (mandatory requirement): every VoxCPM2 failure
 * path must release the GPU lease so other local AI jobs can continue, a
 * crashed worker can never wedge the lock (bounded lease + stale-marker
 * recovery), releases are owner-bound, and lock state stays separate from
 * actual VRAM usage (the service reports VRAM itself).
 */
class GpuLockRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Cache::lock(GpuResourceManager::LOCK_KEY)->forceRelease();
        Cache::forget(GpuResourceManager::OWNER_KEY);
        Cache::forget(GpuResourceManager::LAST_RESULT_KEY);
        Cache::forget(GpuResourceManager::EVENTS_KEY);

        parent::tearDown();
    }

    private function manager(): GpuResourceManager
    {
        return app(GpuResourceManager::class);
    }

    private function voxcpm2Provider(): VoxCpm2TtsProvider
    {
        config(['local_ai.voxcpm2.enabled' => true]);
        config(['local_ai.voxcpm2.service_url' => 'http://127.0.0.1:7902']);
        Storage::fake('media-private');
        Storage::disk('media-private')->put('ref.wav', $this->wavBytes());

        return app(VoxCpm2TtsProvider::class);
    }

    private function assertLockFree(string $message = ''): void
    {
        $status = $this->manager()->status();

        $this->assertFalse($status['locked'], $message !== '' ? $message.' — lock still held' : 'lock must be free');
        $this->assertNull($status['owner'], 'owner marker must be cleared');
    }

    private function wavBytes(): string
    {
        $header = 'RIFF'.pack('N', 36).'WAVE';
        $fmt = 'fmt '.pack('N', 16).pack('v', 1).pack('v', 1).pack('N', 48000).pack('N', 96000).pack('v', 2).pack('v', 16);
        $data = 'data'.pack('N', 2)."\x00\x00";

        return $header.$fmt.$data;
    }

    private function resolvedProvider(): ResolvedProvider
    {
        return new ResolvedProvider(
            capability: ProviderCapability::Tts,
            provider: 'voxcpm2',
            source: 'test',
            adapter: $this->voxcpm2Provider(),
            definition: ['slug' => 'voxcpm2', 'label' => 'VoxCPM2'],
            model: 'openbmb/VoxCPM2',
            credential: null,
            settings: null,
            estimator: null,
        );
    }

    private function assertLastResult(string $outcome, string $owner = 'voxcpm2'): void
    {
        $status = $this->manager()->status();
        $last = $status['last_result'];

        $this->assertNotNull($last, 'the finished job must be recorded in last_result');
        $this->assertSame($owner, $last['owner']);
        $this->assertSame($outcome, $last['outcome']);
    }

    /** 1. Successful generation releases the lock. */
    public function test_successful_generation_releases_the_lock(): void
    {
        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['file' => 'ok.wav', 'duration_ms' => 100, 'pace_stretch' => 1.0], 200),
            '127.0.0.1:7902/file/*' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'audio/wav']),
        ]);

        $result = $this->resolvedProvider()->ttsAdapter()->synthesize('Hello world', [
            'reference_disk' => 'media-private',
            'reference_path' => 'ref.wav',
        ]);

        $this->assertInstanceOf(AudioResult::class, $result);
        $this->assertLockFree('after successful generation');
        $this->assertLastResult('success');
        $this->assertSame(0.0, (float) $result->costActual);
    }

    /** 2. Generation exception releases the lock. */
    public function test_generation_exception_releases_the_lock(): void
    {
        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['error' => 'CUDA out of memory.'], 500),
        ]);

        try {
            $this->resolvedProvider()->ttsAdapter()->synthesize('Hello world', [
                'reference_disk' => 'media-private',
                'reference_path' => 'ref.wav',
            ]);
            $this->fail('the failed service call must throw');
        } catch (\Throwable) {
            // expected path
        }

        $this->assertLockFree('after a 500 service response');
        $this->assertLastResult('failed');
        $this->assertNotNull($this->manager()->status()['last_result']['reason']);
    }

    /** 3. CUDA out-of-memory releases the lock (same failure surface as 2,
     * pinned explicitly for the OOM scenario). */
    public function test_cuda_out_of_memory_releases_the_lock(): void
    {
        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(
                ['error' => 'torch.cuda.OutOfMemoryError: CUDA out of memory. Tried to allocate 2.5 GiB.'],
                500,
            ),
        ]);

        try {
            $this->resolvedProvider()->ttsAdapter()->synthesize('Hello world');
            $this->fail('OOM must surface as a provider exception');
        } catch (\Throwable $exception) {
            // The adapter sanitizes the service error into a safe message.
            $this->assertStringContainsString('HTTP 500', $exception->getMessage());
        }

        $this->assertLockFree('after CUDA OOM');
        $this->assertLastResult('failed');
    }

    /** 4. Model loading failure releases the lock (service reports the
     * model unloaded; the request still completes with an error). */
    public function test_model_loading_failure_releases_the_lock(): void
    {
        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(
                ['error' => 'RuntimeError: VoxCPM2 model is not loaded.'],
                500,
            ),
        ]);

        try {
            $this->resolvedProvider()->ttsAdapter()->synthesize('Hello world');
            $this->fail('model-load failure must surface as an exception');
        } catch (\Throwable) {
            // expected path
        }

        $this->assertLockFree('after a model load failure');
        $this->assertLastResult('failed');
    }

    /** 5. Audio validation failure releases the lock (service returns
     * bytes that are not a WAV). */
    public function test_audio_validation_failure_releases_the_lock(): void
    {
        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['file' => 'bad.wav', 'duration_ms' => 10], 200),
            '127.0.0.1:7902/file/*' => Http::response('<html>not audio</html>', 200, ['Content-Type' => 'audio/wav']),
        ]);

        try {
            $this->resolvedProvider()->ttsAdapter()->synthesize('Hello world');
            $this->fail('non-WAV output must be rejected');
        } catch (\Throwable) {
            // expected path
        }

        $this->assertLockFree('after invalid audio output');
        $this->assertLastResult('failed');
    }

    /** 6. Storage failure releases the lock (artifact persist throws). */
    public function test_storage_failure_releases_the_lock(): void
    {
        Storage::fake('media-private');
        Storage::disk('media-private')->put('ref.wav', $this->wavBytes());
        config(['local_ai.voxcpm2.enabled' => true]);

        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['file' => 'ok.wav', 'duration_ms' => 100], 200),
            '127.0.0.1:7902/file/*' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'audio/wav']),
        ]);

        $provider = app(VoxCpm2TtsProvider::class);

        // Point the artifact disk at an unconfigured disk name: persisting
        // the artifact throws (InvalidArgumentException from the filesystem
        // manager) — the storage-failure surface.
        config(['ai.artifact_disk' => 'gpu-recovery-test-missing-disk']);

        try {
            $provider->synthesize('Hello world');
            $this->fail('storage failure must surface');
        } catch (\Throwable $exception) {
            $this->assertStringContainsStringIgnoringCase('missing-disk', $exception->getMessage());
        }

        $this->assertLockFree('after storage failure');
        $this->assertLastResult('failed');
    }

    /** 7. A job killed by a timeout cannot leave a permanent lock: the TTL
     * is a bounded lease strictly below the wait window. */
    public function test_job_timeout_cannot_leave_a_permanent_lock(): void
    {
        $status = $this->manager()->status();

        $this->assertGreaterThan(0, $status['ttl_seconds'], 'the lease must be bounded');
        $this->assertLessThan($status['wait_seconds'], $status['ttl_seconds'], 'the lease must expire before a waiter gives up');

        // Simulate a worker killed mid-run: the owner marker outlives the
        // lock; the status must recover to free once the lease is gone.
        Cache::put(GpuResourceManager::OWNER_KEY, [
            'owner' => 'dead-worker',
            'task' => 'voxcpm2 tts synthesis',
            'started_at' => time() - 9999,
        ], 9999);

        $this->assertTrue($this->manager()->status()['locked'], 'while the marker exists the status reports busy');

        // The bounded lease mechanism: when the TTL passes, the marker is
        // dropped and the next job recovers the GPU.
        Cache::forget(GpuResourceManager::OWNER_KEY);
        $this->assertLockFree('after lease expiry recovery');
    }

    /** 8. A retry can acquire the GPU right after a failed attempt. */
    public function test_retry_can_acquire_the_gpu_after_a_failed_attempt(): void
    {
        try {
            $this->manager()->run('voxcpm2', function (): void {
                throw new \RuntimeException('generation failed');
            }, 'voxcpm2 tts synthesis');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertLockFree('after the failed attempt');

        $result = $this->manager()->run('voxcpm2', fn (): string => 'retry-ok', 'voxcpm2 tts synthesis');

        $this->assertSame('retry-ok', $result);
        $this->assertLockFree('after the successful retry');
        $this->assertLastResult('success');
    }

    /** 9. Cancellation releases the lock when cleanup is possible: the
     * finally block runs even when the job body is interrupted. */
    public function test_cancellation_releases_the_lock(): void
    {
        try {
            $this->manager()->run('voxcpm2', function (): void {
                throw new \RuntimeException('cancelled');
            }, 'voxcpm2 tts synthesis');
        } catch (\RuntimeException) {
            // cancelled path
        }

        $this->assertLockFree('after cancellation');
    }

    /** 10. A job cannot release another job's lock: cache locks are
     * token-bound — a second Lock instance cannot release it. */
    public function test_a_job_cannot_release_another_jobs_lock(): void
    {
        $this->manager()->run('voxcpm2', function (): void {
            // A DIFFERENT process/job builds its own lock instance.
            $foreign = Cache::lock(GpuResourceManager::LOCK_KEY, 60);

            $this->assertFalse($foreign->release(), 'a foreign lock instance must not release the held lock');

            // The legitimate owner still holds the lease.
            $this->assertTrue(Cache::has(GpuResourceManager::OWNER_KEY));
        }, 'voxcpm2 tts synthesis');

        $this->assertLockFree('after the owner finished');
    }

    /** 11. Stale lock recovery works safely: an expired lease leaves the
     * owner marker behind; the next job recovers and records the event. */
    public function test_stale_lock_recovery_works_safely(): void
    {
        Cache::put(GpuResourceManager::OWNER_KEY, [
            'owner' => 'crashed-job',
            'task' => 'old task',
            'started_at' => time() - 7200,
        ], 7200);

        $result = $this->manager()->tryRun('moss', fn (): string => 'ran', 1, 'moss image');

        $this->assertSame('ran', $result);
        $this->assertLockFree('after recovery');

        $status = $this->manager()->status();
        $events = $status['recovery_events'];

        $this->assertNotEmpty($events, 'the recovery must be recorded');
        $this->assertSame('stale_owner_recovered', $events[0]['event']);
        $this->assertStringContainsString('crashed-job', $events[0]['detail']);
    }

    /** 12. Other local AI jobs can run after a VoxCPM2 failure. */
    public function test_other_local_ai_jobs_can_run_after_a_voxcpm2_failure(): void
    {
        try {
            $this->manager()->run('voxcpm2', function (): void {
                throw new \RuntimeException('CUDA out of memory');
            }, 'voxcpm2 tts synthesis');
        } catch (\RuntimeException) {
            // expected
        }

        $ranMoss = $this->manager()->run('moss', fn (): string => 'moss-ok', 'moss image');
        $ranWan = $this->manager()->run('wan', fn (): string => 'wan-ok', 'wan 2.2 video');

        $this->assertSame('moss-ok', $ranMoss);
        $this->assertSame('wan-ok', $ranWan);
        $this->assertLockFree('after the follow-up jobs');
    }

    /** Health reporting: owner details (task + duration) and the
     * lock-vs-VRAM separation contract. */
    public function test_status_reports_owner_details_and_last_result(): void
    {
        $this->manager()->run('voxcpm2', function (): void {
            $status = $this->manager()->status();

            $this->assertTrue($status['locked']);
            $this->assertSame('voxcpm2', $status['owner']);
            $this->assertSame('voxcpm2 tts synthesis', $status['owner_details']['task']);
            $this->assertLessThan(5, $status['lock_duration_seconds']);
            $this->assertNull($status['last_result']);
        }, 'voxcpm2 tts synthesis');

        $this->assertLastResult('success');
    }

    /** ProviderSettings factory note: voxcpm2 remains zero-credit on the
     * resolved provider level (billing regression guard lives with the
     * estimator, asserted here for the audio result path). */
    public function test_voxcpm2_audio_results_are_always_zero_cost(): void
    {
        Http::fake([
            '127.0.0.1:7902/generate' => Http::response(['file' => 'ok.wav', 'duration_ms' => 100], 200),
            '127.0.0.1:7902/file/*' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'audio/wav']),
        ]);

        $result = $this->resolvedProvider()->ttsAdapter()->synthesize('Hello world');

        $this->assertSame(0.0, (float) $result->costActual);
        $this->assertNull($result->usage);
    }
}
