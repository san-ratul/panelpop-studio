<?php

namespace App\Services;

use App\AI\Results\ImageResult;
use App\Enums\AssetStatus;
use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\GenerationJob;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Persists freeform Image-Generation-Studio results as NEW `assets` rows
 * (type studio_image). Gallery semantics: every generation keeps its
 * artifact — no previous asset is deleted — and the full generation
 * metadata is stored on the asset for the history/detail panel.
 */
final class StudioImagePersister
{
    public function persistStudioImage(
        Project $project,
        ImageResult $result,
        GenerationJob $job,
        string $provider,
        ?string $model,
        array $generationSettings = [],
    ): Asset {
        return DB::transaction(function () use ($project, $result, $job, $provider, $model, $generationSettings): Asset {
            $asset = Asset::query()->create([
                'project_id' => $project->id,
                'type' => AssetType::StudioImage,
                'disk' => $result->disk,
                'path' => $result->path,
                'original_filename' => basename($result->path),
                'mime' => $result->mime,
                'size_bytes' => $result->sizeBytes,
                'meta' => $this->meta($result, $job, $provider, $model, $generationSettings),
                'status' => AssetStatus::Ready,
            ]);

            return $asset;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(ImageResult $result, GenerationJob $job, string $provider, ?string $model, array $generationSettings): array
    {
        $bytes = (string) Storage::disk($result->disk)->get($result->path);

        return array_merge([
            'provider' => $provider,
            'model' => $model,
            'width' => $result->width,
            'height' => $result->height,
            'checksum' => hash('sha256', $bytes),
            'generation_job_id' => $job->id,
            'generated_at' => now()->toIso8601String(),
            'inference_mode' => $result->meta['inference_mode'] ?? null,
        ], $generationSettings);
    }
}
