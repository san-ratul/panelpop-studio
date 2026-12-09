<?php

namespace App\Http\Requests;

use App\AI\Support\ToolRegistry;
use App\Enums\PresentationMode;
use App\Services\DurationValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:255'],
            'presentation_mode' => ['required', new Enum(PresentationMode::class)],
            'target_duration_seconds' => ['required', 'integer', 'min:'.DurationValidator::MIN_TARGET_SECONDS, 'max:'.DurationValidator::MAX_TARGET_SECONDS],
            'visual_style' => ['required', 'string', 'max:100'],
            'language' => ['sometimes', 'nullable', 'string', 'max:10'],
            'settings' => ['sometimes', 'nullable', 'array'],
            'settings.tool_preset' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];

        $toolSlug = (string) $this->input('settings.tool_preset');
        $tool = ToolRegistry::find($toolSlug);

        // Tool presets narrow the visual-style catalog to their allowed
        // styles; tools without the key keep the unrestricted default.
        if ($tool !== null) {
            $allowedStyles = ToolRegistry::allowedVisualStyles($toolSlug);

            if ($allowedStyles !== null) {
                $rules['visual_style'][] = Rule::in($allowedStyles);
            }
        }

        // Story-series projects additionally carry the shared story seed,
        // the planned episode count and the continuity setting as
        // project-level settings; other tools are unaffected.
        if ($tool !== null && ToolRegistry::isStorySeries($toolSlug)) {
            $rules['settings.story_idea'] = ['required', 'string', 'max:10000'];
            $rules['settings.planned_episodes'] = ['required', 'integer', 'min:1', 'max:100'];
            $rules['settings.story_continuity'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'target_duration_seconds.min' => 'The target duration must be at least 30 seconds.',
            'target_duration_seconds.max' => 'The target duration may not exceed 90 seconds.',
            'settings.story_idea.required' => 'The story idea is required for AI Story Series.',
            'settings.planned_episodes.required' => 'The planned episode count is required for AI Story Series.',
            'settings.planned_episodes.min' => 'The planned episode count must be between 1 and 100.',
            'settings.planned_episodes.max' => 'The planned episode count must be between 1 and 100.',
        ];
    }
}
