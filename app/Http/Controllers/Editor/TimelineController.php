<?php

namespace App\Http\Controllers\Editor;

use App\Enums\AssetType;
use App\Enums\GenerationJobType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Support\GenerationJobPresenter;
use App\Models\Asset;
use App\Models\Project;
use App\Models\Timeline;
use App\Models\Video;
use App\Services\Editor\TimelineBuilder;
use App\Services\Editor\TimelineConflictException;
use App\Services\Editor\TimelinePersistService;
use App\Services\GenerationJobGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Video Editor: multi-track editing timeline for one video.
 *
 * - show(): the editor page with the (initialized-on-first-open) timeline,
 *   the project media library (reusable clips/audio), export history.
 * - update(): explicit save / autosave endpoint with optimistic versioning.
 * - export(): queues the FFmpeg timeline export (ledger job + progress).
 */
final class TimelineController extends Controller
{
    public function __construct(
        private readonly TimelineBuilder $builder,
        private readonly TimelinePersistService $persist,
    ) {}

    public function show(Request $request, Project $project, Video $video): Response
    {
        $this->authorize('view', $video);

        $timeline = $this->builder->ensureForVideo($video);

        $media = $project->assets()
            ->whereIn('type', [
                AssetType::SceneClip->value,
                AssetType::SceneImage->value,
                AssetType::Video->value,
                AssetType::Music->value,
                AssetType::Sfx->value,
                AssetType::VoiceAudio->value,
            ])
            ->where('status', 'ready')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $exportJobs = GenerationJobPresenter::recent($video, GenerationJobType::TimelineExport);

        $videoAsset = $video->assets()
            ->where('type', AssetType::Video->value)
            ->where('status', 'ready')
            ->orderByDesc('id')
            ->first();

        return Inertia::render('Editor/Show', [
            'project' => $project->only(['id', 'title', 'user_id']),
            'video' => [
                'id' => $video->id,
                'title' => $video->title,
                'target_duration_seconds' => $video->target_duration_seconds,
            ],
            'timeline' => $this->present($timeline),
            'media' => $media->map(fn (Asset $asset): array => $this->presentMedia($asset))->all(),
            'exportJobs' => $exportJobs,
            'exportActive' => GenerationJobPresenter::hasActive($exportJobs),
            'exportedAsset' => $videoAsset !== null ? $this->presentMedia($videoAsset) : null,
        ]);
    }

    public function update(Request $request, Project $project, Video $video): JsonResponse
    {
        $this->authorize('update', $video);

        $validated = $request->validate([
            'data' => ['required', 'array'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $timeline = $this->persist->update($video, $validated['data'], (int) $validated['version']);
        } catch (TimelineConflictException $exception) {
            return response()->json([
                'conflict' => true,
                'message' => 'The timeline changed elsewhere while you were editing. Reload the editor to get the latest version.',
                'current_version' => $exception->currentVersion,
            ], 409);
        } catch (\InvalidArgumentException $exception) {
            return response()->json([
                'message' => 'The timeline payload was rejected: '.$exception->getMessage(),
            ], 422);
        }

        return response()->json($this->present($timeline));
    }

    public function export(Request $request, Project $project, Video $video): RedirectResponse
    {
        $this->authorize('update', $video);

        if (GenerationJobPresenter::hasActive(GenerationJobPresenter::recent($video, GenerationJobType::TimelineExport))) {
            return back()->with('warning', 'A timeline export is already running.');
        }

        $this->builder->ensureForVideo($video);

        $guard = app(GenerationJobGuard::class);
        $job = $guard->launch($project, GenerationJobType::TimelineExport, ['video_id' => $video->id], $video);

        return back()->with('success', "Timeline export queued (job #{$job->id}).");
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Timeline $timeline): array
    {
        return [
            'data' => $timeline->data,
            'version' => $timeline->version,
            'updated_at' => $timeline->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentMedia(Asset $asset): array
    {
        $meta = $asset->meta ?? [];

        return [
            'id' => $asset->id,
            'type' => $asset->type->value,
            'mime' => $asset->mime,
            'url' => route('assets.show', ['project' => $asset->project_id, 'asset' => $asset->id]),
            'download_url' => route('assets.show', ['project' => $asset->project_id, 'asset' => $asset->id, 'download' => 1]),
            'duration_ms' => $meta['duration_ms'] ?? null,
            'width' => $meta['width'] ?? null,
            'height' => $meta['height'] ?? null,
            'label' => $meta['prompt'] ?? $asset->original_filename ?? ('Asset #'.$asset->id),
            'scene_id' => $asset->video_id !== null ? $asset->id : null,
        ];
    }
}
