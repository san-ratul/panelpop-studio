<?php

namespace App\Http\Controllers;

use App\AI\Contracts\GenerativeImageProvider;
use App\AI\ProviderManager;
use App\AI\ProviderRegistry;
use App\Enums\AssetStatus;
use App\Enums\AssetType;
use App\Enums\GenerationJobType;
use App\Enums\ProviderCapability;
use App\Http\Controllers\Support\GenerationJobPresenter;
use App\Models\Asset;
use App\Models\Character;
use App\Models\ImagePrompt;
use App\Models\Project;
use App\Services\GenerationJobGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Response;

/**
 * Freeform Image-Generation-Studio: prompt composition, provider/model
 * selection, generation settings validated against the selected provider's
 * capability metadata, queued generation (ledger job + polling), result
 * gallery with metadata, and reuse actions (prompt reuse, character
 * reference assignment).
 */
final class ImageStudioController extends Controller
{
    public function __construct(
        private readonly GenerationJobGuard $jobGuard,
    ) {}

    public function show(Request $request, Project $project): Response
    {
        $this->authorize('update', $project);

        $assets = $project->assets()
            ->where('type', AssetType::StudioImage->value)
            ->where('status', AssetStatus::Ready->value)
            ->orderByDesc('id')
            ->limit(48)
            ->get();

        $jobs = GenerationJobPresenter::recentForProject($project, GenerationJobType::ImageStudio);

        return inertia('ImageStudio/Index', [
            'project' => $project->only(['id', 'title', 'user_id']),
            'gallery' => $assets->map(fn (Asset $asset): array => $this->presentAsset($asset))->all(),
            'jobs' => $jobs,
            'jobsActive' => GenerationJobPresenter::hasActive($jobs),
            'providers' => $this->imageProviders($project),
            'prompts' => $project->imagePrompts()->orderByDesc('id')->limit(50)->get()->map(
                fn (ImagePrompt $prompt): array => $prompt->only(['id', 'prompt', 'negative_prompt', 'label', 'created_at'])
            )->all(),
            'characters' => $project->characters()->orderBy('name')->get(['id', 'name'])->all(),
        ]);
    }

    public function generate(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $providers = $this->imageProviders($project);

        $slugs = array_column($providers, 'slug');

        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in($slugs)],
            'prompt' => ['required', 'string', 'min:3', 'max:8000'],
            'negative_prompt' => ['nullable', 'string', 'max:2000'],
            'width' => ['required', 'integer', 'min:256', 'max:2048'],
            'height' => ['required', 'integer', 'min:256', 'max:2048'],
            'steps' => ['nullable', 'integer', 'min:1', 'max:100'],
            'guidance' => ['nullable', 'numeric', 'min:1', 'max:10'],
            'seed' => ['nullable', 'integer', 'min:0'],
            'num_images' => ['nullable', 'integer', 'min:1', 'max:4'],
            'preset' => ['nullable', 'string', 'max:40'],
            'save_prompt' => ['nullable', 'boolean'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);

        $providerSlug = $validated['provider'];

        // Backend capability validation mirrors the UI: a setting the
        // selected provider does not support is rejected, never silently
        // dropped (provider-specific validation happens again in the job).
        $caps = $this->capabilitiesFor($project, $providerSlug);

        $unsupported = [];

        if (! $caps['negative_prompt'] && trim((string) ($validated['negative_prompt'] ?? '')) !== '') {
            $unsupported[] = 'negative prompt';
        }

        if (! $caps['steps'] && isset($validated['steps'])) {
            $unsupported[] = 'steps';
        }

        if (! $caps['guidance'] && isset($validated['guidance'])) {
            $unsupported[] = 'guidance';
        }

        if (! $caps['seed'] && isset($validated['seed'])) {
            $unsupported[] = 'seed';
        }

        if (! $caps['batch'] && (int) ($validated['num_images'] ?? 1) > 1) {
            $unsupported[] = 'num_images';
        }

        if ($unsupported !== []) {
            return back()->with('warning', sprintf(
                'The selected provider does not support: %s. Adjust the settings for this provider.',
                implode(', ', $unsupported),
            ));
        }

        $width = (int) $validated['width'];
        $height = (int) $validated['height'];

        if ($width < $caps['min_width'] || $width > $caps['max_width']
            || $height < $caps['min_height'] || $height > $caps['max_height']) {
            return back()->with('warning', sprintf(
                'The selected provider supports %dx%d to %dx%d pixels.',
                $caps['min_width'], $caps['min_height'], $caps['max_width'], $caps['max_height'],
            ));
        }

        if ($this->jobGuard->activeJob($project, GenerationJobType::ImageStudio) !== null) {
            return back()->with('warning', 'An Image Studio generation is already running. Wait for it to finish or retry after it fails.');
        }

        $payload = [
            'provider' => $providerSlug,
            'prompt' => $validated['prompt'],
            'negative_prompt' => $validated['negative_prompt'] ?? null,
            'width' => $width,
            'height' => $height,
            'steps' => $validated['steps'] ?? null,
            'guidance' => $validated['guidance'] ?? null,
            'seed' => $validated['seed'] ?? null,
            'num_images' => (int) ($validated['num_images'] ?? 1),
            'preset' => $validated['preset'] ?? null,
        ];

        $job = $this->jobGuard->launch($project, GenerationJobType::ImageStudio, $payload);

        if ($validated['save_prompt'] ?? false) {
            ImagePrompt::query()->create([
                'project_id' => $project->id,
                'label' => $validated['label'] ?? mb_substr($validated['prompt'], 0, 60),
                'prompt' => $validated['prompt'],
                'negative_prompt' => $validated['negative_prompt'] ?? null,
            ]);
        }

        return back()->with('success', "Studio generation queued (job #{$job->id}).");
    }

    public function savePrompt(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'prompt' => ['required', 'string', 'max:8000'],
            'negative_prompt' => ['nullable', 'string', 'max:2000'],
        ]);

        $project->imagePrompts()->create($validated);

        return back()->with('success', 'Prompt saved to the library.');
    }

    public function destroyPrompt(Project $project, ImagePrompt $imagePrompt): RedirectResponse
    {
        $this->authorize('update', $project);

        abort_unless($imagePrompt->project_id === $project->id, 404);

        $imagePrompt->delete();

        return back()->with('success', 'Prompt removed from the library.');
    }

    public function destroyAsset(Project $project, Asset $asset): RedirectResponse
    {
        $this->authorize('update', $project);

        abort_unless($asset->project_id === $project->id && $asset->type === AssetType::StudioImage, 404);

        DB::transaction(function () use ($asset): void {
            Storage::disk($asset->disk)->delete($asset->path);
            $asset->delete();
        });

        return back()->with('success', 'Studio image deleted.');
    }

    /**
     * Uses a studio result as a character's reference image (the file stays
     * in place; the character points at it).
     */
    public function useAsCharacterReference(Request $request, Project $project, Asset $asset): RedirectResponse
    {
        $this->authorize('update', $project);

        abort_unless($asset->project_id === $project->id && $asset->type === AssetType::StudioImage, 404);

        $validated = $request->validate([
            'character_id' => ['required', 'integer', Rule::exists('characters', 'id')->where('project_id', $project->id)],
        ]);

        $character = Character::query()->findOrFail($validated['character_id']);
        $character->update(['reference_asset_id' => $asset->id]);

        return back()->with('success', "Image set as reference for {$character->name}.");
    }

    /**
     * Provider/model selection list for the Image Studio: only providers
     * with freeform Image Studio support are exposed.
     *
     * @return list<array<string, mixed>>
     */
    private function imageProviders(Project $project): array
    {
        $registry = app(ProviderRegistry::class);
        $manager = app(ProviderManager::class);

        $current = null;

        try {
            $current = $manager->configuredProviderSlug(ProviderCapability::Image, $project);
        } catch (\Throwable) {
            $current = null;
        }

        $providers = [];

        foreach ($registry->providersForCapability(ProviderCapability::Image) as $slug) {
            $definition = $registry->definition($slug);

            // The deterministic fake provider is a testing harness, never a
            // user-selectable Image Studio provider.
            if (is_array($definition) && ($definition['test_only'] ?? false) === true) {
                continue;
            }

            $caps = $this->capabilitiesFor($project, $slug);

            if ($caps === null) {
                continue;
            }

            $providers[] = [
                'slug' => $slug,
                'label' => $registry->label($slug),
                'model' => $definition['adapters'] ? ($this->modelFor($slug, $project) ?? $slug) : $slug,
                'local' => (bool) ($definition['local'] ?? false),
                'current' => $slug === $current,
                'capabilities' => $caps,
            ];
        }

        return $providers;
    }

    private function modelFor(string $slug, Project $project): ?string
    {
        try {
            $resolved = app(ProviderManager::class)->resolve(ProviderCapability::Image, $project);

            return $resolved->provider === $slug ? $resolved->model : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Resolves capability metadata for a provider WITHOUT throwing (an
     * unresolvable provider is simply not selectable).
     *
     * @return array<string, mixed>|null
     */
    private function capabilitiesFor(Project $project, string $slug): ?array
    {
        try {
            // Resolve the SPECIFIC slug directly so providers that are not
            // the configured default are still listed with their capability
            // metadata (an unresolvable provider is not selectable).
            $resolved = app(ProviderManager::class)->resolveExplicit($slug, ProviderCapability::Image, $project);
            $adapter = $resolved->adapter;
        } catch (\Throwable) {
            $adapter = null;
        }

        if (! $adapter instanceof GenerativeImageProvider) {
            return null;
        }

        return $adapter->imageCapabilities()->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentAsset(Asset $asset): array
    {
        $meta = $asset->meta ?? [];

        return [
            'id' => $asset->id,
            'url' => route('assets.show', ['project' => $asset->project_id, 'asset' => $asset->id]),
            'download_url' => route('assets.show', ['project' => $asset->project_id, 'asset' => $asset->id, 'download' => 1]),
            'width' => $meta['width'] ?? null,
            'height' => $meta['height'] ?? null,
            'provider' => $meta['provider'] ?? null,
            'model' => $meta['model'] ?? null,
            'prompt' => $meta['prompt'] ?? null,
            'negative_prompt' => $meta['negative_prompt'] ?? null,
            'seed' => $meta['seed'] ?? null,
            'steps' => $meta['steps'] ?? null,
            'guidance' => $meta['guidance'] ?? null,
            'preset' => $meta['preset'] ?? null,
            'generated_at' => $asset->created_at?->toIso8601String(),
        ];
    }
}
