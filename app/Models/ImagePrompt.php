<?php

namespace App\Models;

use Database\Factories\ImagePromptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved Image-Generation-Studio prompt (user-owned library entry):
 * reusable prompt templates with an optional negative prompt.
 */
#[Fillable([
    'project_id', 'label', 'prompt', 'negative_prompt',
])]
final class ImagePrompt extends Model
{
    /** @use HasFactory<ImagePromptFactory> */
    use HasFactory;

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
