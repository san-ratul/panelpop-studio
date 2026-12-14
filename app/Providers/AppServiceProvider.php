<?php

namespace App\Providers;

use App\AI\Cost\BudgetGuard;
use App\AI\CredentialStore;
use App\AI\Fakes\FakeProviderScenario;
use App\AI\LipSync\LipSyncManager;
use App\AI\LipSync\LipSyncProvider;
use App\AI\LipSync\MuseTalkLipSyncAdapter;
use App\AI\LocalAi\LocalAiClient;
use App\AI\ProviderCallRecorder;
use App\AI\ProviderGateway;
use App\AI\ProviderManager;
use App\AI\ProviderRegistry;
use App\AI\ProviderSettingsService;
use App\Models\GenerationJob;
use App\Models\User;
use App\Models\Video;
use App\Observers\GenerationJobObserver;
use App\Services\Gpu\GpuResourceManager;
use App\Services\ProjectStatusService;
use App\Services\Render\ProcessRunner;
use App\Services\Render\RenderSettings;
use App\Services\Render\SymfonyProcessRunner;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ProviderRegistry::class);
        $this->app->singleton(CredentialStore::class);
        $this->app->singleton(ProviderManager::class);
        $this->app->singleton(ProviderCallRecorder::class);
        $this->app->singleton(BudgetGuard::class);
        $this->app->singleton(ProviderGateway::class);
        $this->app->singleton(ProviderSettingsService::class);

        // Local AI foundation: single HTTP client for the local helper
        // services and one shared GPU resource manager (12 GB VRAM card).
        $this->app->singleton(LocalAiClient::class);
        $this->app->singleton(GpuResourceManager::class);
        // Lip sync adapter (MuseTalk service; unavailable until installed).
        $this->app->singleton(LipSyncProvider::class, MuseTalkLipSyncAdapter::class);
        $this->app->singleton(LipSyncManager::class);

        // Phase 6 rendering: processes always run through the injectable
        // runner (tests stub it; production uses Symfony Process with
        // argument arrays).
        $this->app->bind(ProcessRunner::class, SymfonyProcessRunner::class);

        // Render settings resolve from config at resolution time so tests
        // can override config() freely between resolutions.
        $this->app->bind(RenderSettings::class, RenderSettings::fromConfig(...));

        $this->app->bind(LoggerInterface::class, function (): LoggerInterface {
            return logger()->channel(config('ai.log_channel') ?? config('logging.default'));
        });

        if ($this->app->environment('testing')) {
            $this->app->singleton(FakeProviderScenario::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Admin authorization for internal cost analytics: ordinary users are
        // never allowed to see other users' usage or aggregate platform
        // costs (D-030). Nothing else in the app requires admin rights.
        Gate::define('admin', fn (User $user): bool => (bool) $user->is_admin);

        // The project status is a derived aggregate of its videos' pipeline
        // states — keep it in sync whenever any video row changes.
        Video::saved(fn (Video $video) => app(ProjectStatusService::class)->syncForVideo($video));
        Video::deleted(fn (Video $video) => app(ProjectStatusService::class)->syncForVideo($video));

        // Credit reconciliation (AITUBER mission §9): centralized terminal-
        // state hook so billing can never be forgotten by a job type.
        GenerationJob::observe(GenerationJobObserver::class);
    }
}
