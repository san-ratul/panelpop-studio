<?php

namespace App\Models;

use Database\Factories\VoiceProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reusable custom voice: either a CLONED voice (reference-audio voice
 * conditioning through the sample upload + transcript — VoxCPM2 zero-shot
 * cloning or ElevenLabs professional cloning) or a PRESET voice saved from
 * a provider voice library entry for quick reuse across projects.
 *
 * Cloned voices REQUIRE the consent metadata (consent_confirmed_at +
 * consent_statement): the user must confirm they own the voice or have the
 * voice owner's permission before a profile is created.
 */
#[Fillable([
    'user_id', 'name', 'description', 'kind', 'provider', 'model',
    'provider_voice_id', 'voice_sample_id', 'reference_text',
    'language', 'accent', 'gender', 'meta',
    'consent_confirmed_at', 'consent_statement',
])]
final class VoiceProfile extends Model
{
    /** @use HasFactory<VoiceProfileFactory> */
    use HasFactory;

    public const KIND_CLONED = 'cloned';

    public const KIND_PRESET = 'preset';

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'consent_confirmed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(VoiceSample::class, 'voice_sample_id');
    }

    public function isCloned(): bool
    {
        return $this->kind === self::KIND_CLONED;
    }
}
