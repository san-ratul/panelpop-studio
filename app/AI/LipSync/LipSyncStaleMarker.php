<?php

namespace App\AI\LipSync;

use App\Models\Scene;

/**
 * Marks lip-sync results stale when the audio that drives them changes.
 * Stale results are KEPT (never silently discarded) until a regeneration
 * succeeds — Part 9 stale handling. No service dependencies: safe to call
 * from any job.
 */
final class LipSyncStaleMarker
{
    public function markStale(Scene $scene, string $reason): void
    {
        if ($scene->lipsync_status !== 'ready') {
            return;
        }

        $scene->update([
            'lipsync_status' => 'stale',
            'lipsync_stale_at' => now(),
            'lipsync_meta' => array_merge((array) ($scene->lipsync_meta ?? []), [
                'stale_reason' => mb_substr($reason, 0, 300),
            ]),
        ]);
    }
}
