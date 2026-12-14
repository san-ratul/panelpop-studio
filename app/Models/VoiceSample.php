<?php

namespace App\Models;

use Database\Factories\VoiceSampleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A private voice sample upload (voice-cloning reference audio). Samples
 * belong to the uploading user, live on the private media disk and are
 * never exposed publicly — they are read by the local TTS service only
 * through the server-side adapter.
 */
#[Fillable([
    'user_id', 'disk', 'path', 'original_filename', 'mime', 'size_bytes', 'duration_ms', 'status',
])]
final class VoiceSample extends Model
{
    /** @use HasFactory<VoiceSampleFactory> */
    use HasFactory;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function profiles(): HasMany
    {
        return $this->hasMany(VoiceProfile::class);
    }
}
