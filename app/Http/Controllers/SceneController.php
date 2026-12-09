<?php

namespace App\Http\Controllers;

use App\Enums\GenerationJobType;
use App\Enums\SceneStatus;
use App\Http\Requests\ReorderScenesRequest;
use App\Http\Requests\SceneRequest;
use App\Models\DialogueLine;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Video;
use App\Services\GenerationJobGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SceneController extends Controller
{
    public function __construct(
        private readonly GenerationJobGuard $jobGuard,
    ) {}

    public function store(SceneRequest $request, Project $project, Video $video): RedirectResponse
    {
        $this->authorize('create', [Scene::class, $video]);

        $data = $request->validated();
        $data['story_id'] = $video->story?->id;

        DB::transaction(function () use ($video, &$data): void {
            $data['number'] ??= (int) $video->scenes()->lockForUpdate()->max('number') + 1;
            $video->scenes()->create($data);
        });

        return redirect()->route('storyboard.show', [$project, $video])
            ->with('success', 'Scene added.');
    }

    public function update(SceneRequest $request, Project $project, Video $video, Scene $scene): RedirectResponse
    {
        $this->authorize('update', $scene);

        $scene->update($request->validated());

        return redirect()->route('storyboard.show', [$project, $video])
            ->with('success', 'Scene updated.');
    }

    public function destroy(Project $project, Video $video, Scene $scene): RedirectResponse
    {
        $this->authorize('delete', $scene);

        DB::transaction(function () use ($video, $scene): void {
            $scene->delete();
            self::renumber($video->scenes()->orderBy('number')->pluck('id')->all());
        });

        return redirect()->route('storyboard.show', [$project, $video])
            ->with('success', 'Scene deleted.');
    }

    public function reorder(ReorderScenesRequest $request, Project $project, Video $video): RedirectResponse
    {
        $this->authorize('view', $video);

        $sceneIds = $request->validated('scene_ids');
        $videoSceneIds = $video->scenes()->pluck('id')->all();

        sort($sceneIds);
        $sortedVideoSceneIds = $videoSceneIds;
        sort($sortedVideoSceneIds);

        if ($sceneIds !== $sortedVideoSceneIds) {
            return redirect()->route('storyboard.show', [$project, $video])
                ->withErrors(['scene_ids' => 'The scene order must contain every scene of this video exactly once.']);
        }

        DB::transaction(fn () => self::renumber($request->input('scene_ids')));

        return redirect()->route('storyboard.show', [$project, $video])
            ->with('success', 'Scenes reordered.');
    }

    public function generateImage(Request $request, Project $project, Video $video, Scene $scene): RedirectResponse
    {
        $this->authorize('update', $scene);

        // Safety Prompt Recovery UI: after a safety rejection the user may
        // retry with a manually edited prompt — it overrides the composed
        // prompt for this generation only (scene content stays untouched).
        $validated = $request->validate([
            'image_prompt' => ['nullable', 'string', 'max:4000'],
        ]);

        $promptOverride = isset($validated['image_prompt']) && trim($validated['image_prompt']) !== ''
            ? trim($validated['image_prompt'])
            : null;

        // Explicit per-scene intent supersedes any live job for this scene:
        // an aborted request or killed worker leaves a dead queued/running
        // ledger row that would otherwise block regeneration until the
        // stale sweep. Cancelling the row is safe — a queue job whose ledger
        // row is no longer queued exits early (GenerateSceneImageJob::handle).
        $this->jobGuard->cancelActiveForSubject($project, GenerationJobType::SceneImage, 'scene_id', $scene->id);

        // Explicit per-scene action: regenerating a ready scene is intended,
        // so force is set for scenes that already have an image. The pending
        // state is marked BEFORE the launch: with the sync queue driver the
        // job runs inline and would otherwise be overwritten afterwards.
        $force = $scene->status === SceneStatus::Ready;

        if (! $force) {
            $scene->update(['status' => SceneStatus::ImagePending, 'error_message' => null]);
        }

        $payload = [
            'scene_id' => $scene->id,
            'scene_number' => $scene->number,
            'force' => $force,
        ];

        if ($promptOverride !== null) {
            $payload['prompt_override'] = $promptOverride;
        }

        $this->jobGuard->launch($project, GenerationJobType::SceneImage, $payload, $video);

        return redirect()->route('storyboard.show', [$project, $video])
            ->with('success', sprintf('Image generation queued for scene %d.', $scene->number));
    }

    /**
     * Two-phase renumber (offset, then final) to respect the (video_id, number) unique index.
     *
     * @param  list<int>  $orderedSceneIds
     */
    public static function renumber(array $orderedSceneIds): void
    {
        $offset = 10000;
        foreach ($orderedSceneIds as $id) {
            Scene::where('id', $id)->increment('number', $offset);
        }
        foreach (array_values($orderedSceneIds) as $index => $id) {
            Scene::where('id', $id)->update(['number' => $index + 1]);
        }
    }

    public static function present(Scene $scene): array
    {
        $narrationMeta = $scene->narrationAudioAsset?->meta ?? [];
        $clipMeta = $scene->videoAsset?->meta ?? [];
        $imageMeta = is_array($scene->imageAsset?->meta) ? $scene->imageAsset->meta : [];
        $safetyRecovery = is_array($imageMeta['safety_recovery'] ?? null) ? $imageMeta['safety_recovery'] : null;

        return [
            'id' => $scene->id,
            'number' => $scene->number,
            'duration_seconds' => (float) $scene->duration_seconds,
            'background_description' => $scene->background_description,
            'image_prompt' => $scene->image_prompt,
            'narration_text' => $scene->narration_text,
            'narration_voice_instructions' => $scene->narration_voice_instructions,
            'motion_action' => $scene->motion_action,
            'motion_camera' => $scene->motion_camera,
            'motion_environment' => $scene->motion_environment,
            'speech_bubble_settings' => $scene->speech_bubble_settings,
            'status' => $scene->status->value,
            'error_message' => $scene->error_message,
            'has_image' => $scene->image_asset_id !== null,
            'image_url' => $scene->image_asset_id !== null
                ? route('assets.show', ['project' => $scene->video->project_id, 'asset' => $scene->image_asset_id])
                : null,
            // Safety Prompt Recovery summary (asset meta): the current image
            // was generated with an automatically adjusted prompt.
            'image_prompt_adjusted' => is_array($safetyRecovery) && ($safetyRecovery['adjusted'] ?? false) === true,
            'adjusted_image_prompt' => is_array($safetyRecovery) && is_string($safetyRecovery['final_prompt'] ?? null)
                ? $safetyRecovery['final_prompt']
                : null,
            'original_image_prompt' => is_array($safetyRecovery) && is_string($safetyRecovery['original_prompt'] ?? null)
                ? $safetyRecovery['original_prompt']
                : null,
            'has_clip' => $scene->video_asset_id !== null,
            'clip_url' => $scene->video_asset_id !== null
                ? route('assets.show', ['project' => $scene->video->project_id, 'asset' => $scene->video_asset_id])
                : null,
            'clip_model' => is_array($clipMeta) ? ($clipMeta['model'] ?? null) : null,
            'video_error_message' => $scene->video_error_message,
            'has_narration_audio' => $scene->narration_audio_asset_id !== null,
            'narration_audio_url' => $scene->narration_audio_asset_id !== null
                ? route('assets.show', ['project' => $scene->video->project_id, 'asset' => $scene->narration_audio_asset_id])
                : null,
            'narration_duration_ms' => is_array($narrationMeta) ? ($narrationMeta['duration_ms'] ?? null) : null,
            'narration_exceeds_scene_duration' => is_array($narrationMeta) ? ($narrationMeta['exceeds_scene_duration'] ?? false) : false,
            'dialogue_lines' => $scene->dialogueLines->map(
                static fn (DialogueLine $line): array => SceneDialogueLineController::present($line)
            )->values()->all(),
        ];
    }
}
