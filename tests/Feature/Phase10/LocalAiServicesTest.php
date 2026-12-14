<?php

namespace Tests\Feature\Phase10;

use App\AI\Providers\LocalAi\LocalAiCostEstimator;
use App\Enums\GenerationJobType;
use App\Enums\ProviderCapability;
use App\Jobs\ExportTimelineJob;
use App\Jobs\GenerateLipSyncJob;
use App\Jobs\GenerateStudioImageJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Video;
use App\Services\Cost\PricingEngine;
use App\Services\GenerationJobGuard;
use App\Services\Gpu\GpuBusyException;
use App\Services\Gpu\GpuResourceManager;
use App\Services\LocalAi\LocalAiHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Local AI foundation acceptance: health snapshot, GPU serialization (the
 * 12 GB VRAM constraint), the explicit local-zero-cost policy, and the
 * queue mapping of the new GenerationJobType cases.
 */
class LocalAiServicesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Cache::lock(GpuResourceManager::LOCK_KEY)->forceRelease();
        Cache::forget(GpuResourceManager::OWNER_KEY);

        parent::tearDown();
    }

    public function test_health_snapshot_reports_each_service_and_gpu_lock(): void
    {
        Http::fake([
            'http://127.0.0.1:7901/health' => Http::response(['status' => 'ok', 'loaded' => true], 200),
            'http://127.0.0.1:7902/health' => Http::response(['status' => 'ok', 'loaded' => true], 200),
            'http://127.0.0.1:8188/system_stats' => Http::response(['system' => ['comfyui_version' => '0.48.1']], 200),
        ]);

        $snapshot = app(LocalAiHealthService::class)->snapshot();

        $this->assertTrue($snapshot['moss']['available']);
        $this->assertTrue($snapshot['voxcpm2']['available']);
        $this->assertTrue($snapshot['comfyui']['available']);
        $this->assertFalse($snapshot['musetalk']['enabled']);
        $this->assertFalse($snapshot['gpu']['locked']);
    }

    public function test_gpu_manager_serializes_concurrent_gpu_jobs(): void
    {
        $manager = app(GpuResourceManager::class);
        $order = [];

        $manager->run('moss-image', function () use (&$order, $manager): void {
            $order[] = 'moss-start';

            // A second GPU job cannot enter while the first holds the lock.
            $result = $manager->tryRun('voxcpm2', function () use (&$order): void {
                $order[] = 'voxcpm-inside';
            }, 1);

            $order[] = 'moss-end';
            $this->assertNull($result);
        });

        $this->assertSame(['moss-start', 'moss-end'], $order);

        // The lock is released after success.
        $result = $manager->tryRun('voxcpm2', fn (): string => 'ran', 1);
        $this->assertSame('ran', $result);
    }

    public function test_gpu_manager_releases_the_lock_after_a_failure(): void
    {
        $manager = app(GpuResourceManager::class);

        try {
            $manager->run('wan', function (): void {
                throw new \RuntimeException('generation failed');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $result = $manager->tryRun('moss', fn (): string => 'ran', 1);
        $this->assertSame('ran', $result);
    }

    public function test_gpu_manager_raises_a_retryable_busy_exception_when_the_wait_expires(): void
    {
        config(['local_ai.gpu_lock.wait_seconds' => 1]);

        $manager = app(GpuResourceManager::class);

        $manager->run('moss-image', function () use ($manager): void {
            $this->expectException(GpuBusyException::class);
            $manager->run('wan', fn (): string => 'never');
        });
    }

    public function test_local_generation_records_an_explicit_zero_cost(): void
    {
        $estimator = new LocalAiCostEstimator;

        foreach ([ProviderCapability::Image, ProviderCapability::Tts, ProviderCapability::Video] as $capability) {
            $this->assertSame(0.0, $estimator->estimate($capability, 'moss', null, null));
        }
    }

    public function test_pricing_engine_reports_local_providers_as_free_local_gpu(): void
    {
        $pricing = app(PricingEngine::class);
        $estimate = $pricing->estimateCredits('moss', 'MOSS-Image-SFT', 1);

        $this->assertSame(0, $estimate->credits);
        $this->assertSame('local_gpu', $estimate->pricingUnit);
    }

    public function test_new_job_types_map_to_their_queue_jobs(): void
    {
        $guard = app(GenerationJobGuard::class);
        $project = Project::factory()->create();
        $video = Video::factory()->for($project)->create();

        $studioJob = $guard->launch($project, GenerationJobType::ImageStudio, ['prompt' => 'test']);
        $this->assertInstanceOf(GenerateStudioImageJob::class, $guard->queueJobFor($studioJob->type, $project, $studioJob, $studioJob->payload));

        $exportJob = $guard->launch($project, GenerationJobType::TimelineExport, [], $video);
        $this->assertInstanceOf(ExportTimelineJob::class, $guard->queueJobFor($exportJob->type, $project, $exportJob, $exportJob->payload));

        $scene = Scene::factory()->for($video)->create();
        $lipsyncJob = $guard->launch($project, GenerationJobType::LipSync, ['scene_id' => $scene->id], $video);
        $this->assertInstanceOf(GenerateLipSyncJob::class, $guard->queueJobFor($lipsyncJob->type, $project, $lipsyncJob, $lipsyncJob->payload));
    }
}
