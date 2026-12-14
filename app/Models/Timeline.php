<?php

namespace App\Models;

use Database\Factories\TimelineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The persistent multi-track editing timeline for one video (Video Editor).
 * `data` holds the complete track/clip graph; `version` is an optimistic
 * locking counter — saves that arrive with a stale version are rejected
 * rather than clobbering concurrent edits.
 *
 * data = {
 *   tracks: [{id, type: video|dialogue|narration|music|sfx|subtitle, name, order}],
 *   clips:  [{id, trackId, type, assetId, start, sourceIn, sourceOut, duration,
 *             volume, muted, fadeIn, fadeOut, transition, label, meta}]
 * }
 */
#[Fillable([
    'video_id', 'data', 'version',
])]
final class Timeline extends Model
{
    /** @use HasFactory<TimelineFactory> */
    use HasFactory;

    public const TRACK_TYPES = ['video', 'dialogue', 'narration', 'music', 'sfx', 'subtitle'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'version' => 'integer',
        ];
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }
}
