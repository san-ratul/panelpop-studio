<?php

namespace App\Http\Controllers;

use App\AI\LipSync\LipSyncManager;
use App\Enums\GenerationJobType;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Video;
use App\Services\GenerationJobGuard;
use Illuminate\Http\RedirectResponse;

/**
 * Scene lip sync (Part 9): queue a lip-sync generation for one scene and
 * report adapter health. The job runs the MuseTalk adapter (installed
 * model required) and stores a NEW video asset — the original clip is
 * never overwritten. Replacing dialogue audio marks the result stale.
 */
final class SceneLipSyncController extends Controller
{
    public function __construct(
        private readonly LipSyncManager $lipsync,
        private readonly GenerationJobGuard $guard,
    ) {}

    public function generate(Project $project, Video $video, Scene $scene): RedirectResponse
    {
        $this->authorize('update', $video);

        abort_unless($scene->video_id === $video->id, 404);

        $health = $this->lipsync->health();

        if (! $health['available']) {
            return back()->with('warning', 'Lip sync is unavailable: '.$health['info']);
        }

        $this->guard->launch($project, GenerationJobType::LipSync, [
            'scene_id' => $scene->id,
        ], $video);

        return back()->with('success', "Lip sync queued for scene {$scene->number}.");
    }
}
