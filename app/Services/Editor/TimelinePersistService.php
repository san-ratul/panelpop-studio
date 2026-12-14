<?php

namespace App\Services\Editor;

use App\Models\Asset;
use App\Models\Project;
use App\Models\Timeline;
use App\Models\Video;
use Illuminate\Support\Facades\DB;

/**
 * Validates and persists an incoming editor timeline payload (safe, version
 * -checked, ownership-checked). Validation is structural: track ids/types
 * come from a fixed set, clips must reference existing project assets, all
 * numeric ranges are bounded. NEVER overwrites original generated media —
 * the timeline only references assets.
 */
final class TimelinePersistService
{
    private const MAX_DURATION_SECONDS = 3600.0;

    public function update(Video $video, array $data, int $expectedVersion): Timeline
    {
        $normalized = $this->validate($video->project, $data);

        return DB::transaction(function () use ($video, $normalized, $expectedVersion): Timeline {
            $timeline = Timeline::query()->where('video_id', $video->id)->lockForUpdate()->first();

            if ($timeline === null) {
                $timeline = Timeline::query()->create([
                    'video_id' => $video->id,
                    'data' => $normalized,
                    'version' => 2,
                ]);

                return $timeline;
            }

            if ($timeline->version !== $expectedVersion) {
                throw new TimelineConflictException($timeline->version);
            }

            $timeline->update([
                'data' => $normalized,
                'version' => $timeline->version + 1,
            ]);

            return $timeline;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function validate(Project $project, array $data): array
    {
        $tracks = $data['tracks'] ?? null;
        $clips = $data['clips'] ?? null;

        if (! is_array($tracks) || ! is_array($clips)) {
            throw new \InvalidArgumentException('The timeline payload must contain tracks and clips.');
        }

        if (count($tracks) > 12) {
            throw new \InvalidArgumentException('Too many tracks (maximum 12).');
        }

        $trackIds = [];
        $trackTypes = [];

        foreach ($tracks as $index => $track) {
            if (! is_array($track)) {
                throw new \InvalidArgumentException('Every track must be an object.');
            }

            $id = $track['id'] ?? null;
            $type = $track['type'] ?? null;

            if (! is_string($id) || $id === '' || strlen($id) > 40) {
                throw new \InvalidArgumentException('Track ids must be strings of at most 40 characters.');
            }

            if (! is_string($type) || ! in_array($type, Timeline::TRACK_TYPES, true)) {
                throw new \InvalidArgumentException(sprintf('Track "%s" has an unsupported type.', $id));
            }

            if (isset($trackIds[$id])) {
                throw new \InvalidArgumentException(sprintf('Duplicate track id "%s".', $id));
            }

            $trackIds[$id] = true;
            $trackTypes[$id] = $type;
            $tracks[$index] = [
                'id' => $id,
                'type' => $type,
                'name' => is_string($track['name'] ?? null) && trim($track['name']) !== '' ? mb_substr(trim($track['name']), 0, 60) : ucfirst($type),
                'order' => is_numeric($track['order'] ?? null) ? (int) $track['order'] : $index,
                'hidden' => filter_var($track['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        $assetIds = [];

        foreach ($clips as $index => $clip) {
            if (! is_array($clip)) {
                throw new \InvalidArgumentException('Every clip must be an object.');
            }

            $id = $clip['id'] ?? null;
            $trackId = $clip['trackId'] ?? null;

            if (! is_string($id) || $id === '' || strlen($id) > 40) {
                throw new \InvalidArgumentException('Clip ids must be strings of at most 40 characters.');
            }

            if (! is_string($trackId) || ! isset($trackIds[$trackId])) {
                throw new \InvalidArgumentException(sprintf('Clip "%s" references an unknown track.', $id));
            }

            $type = $clip['type'] ?? $trackTypes[$trackId];

            if (! is_string($type) || ! in_array($type, ['video', 'still', 'narration', 'dialogue', 'music', 'sfx', 'subtitle'], true)) {
                throw new \InvalidArgumentException(sprintf('Clip "%s" has an unsupported type.', $id));
            }

            $assetId = $clip['assetId'] ?? null;

            if ($type !== 'subtitle') {
                if (! is_numeric($assetId)) {
                    throw new \InvalidArgumentException(sprintf('Clip "%s" must reference a media asset.', $id));
                }

                $assetId = (int) $assetId;

                if (! isset($assetIds[$assetId])) {
                    $asset = Asset::query()->where('project_id', $project->id)->find($assetId);

                    if ($asset === null) {
                        throw new \InvalidArgumentException(sprintf('Clip "%s" references an asset outside this project.', $id));
                    }

                    $assetIds[$assetId] = true;
                }
            }

            $start = $clip['start'] ?? null;
            $duration = $clip['duration'] ?? null;

            if (! is_numeric($start) || ! is_numeric($duration)) {
                throw new \InvalidArgumentException(sprintf('Clip "%s" needs numeric start and duration.', $id));
            }

            $start = max(0.0, round((float) $start, 3));
            $duration = min(self::MAX_DURATION_SECONDS, max(0.05, round((float) $duration, 3)));

            $sourceIn = is_numeric($clip['sourceIn'] ?? null) ? max(0.0, (float) $clip['sourceIn']) : 0.0;
            $sourceOut = is_numeric($clip['sourceOut'] ?? null) ? max(0.0, (float) $clip['sourceOut']) : null;

            $normalizedClip = [
                'id' => $id,
                'trackId' => $trackId,
                'type' => $type,
                'assetId' => $type === 'subtitle' ? null : $assetId,
                'start' => $start,
                'sourceIn' => $sourceIn,
                'sourceOut' => $sourceOut,
                'duration' => $duration,
                'volume' => $this->volume($clip),
                'muted' => filter_var($clip['muted'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'fadeIn' => $this->fade($clip['fadeIn'] ?? null, $duration),
                'fadeOut' => $this->fade($clip['fadeOut'] ?? null, $duration),
                'label' => is_string($clip['label'] ?? null) ? mb_substr($clip['label'], 0, 120) : '',
            ];

            if (is_array($clip['transition'] ?? null)) {
                $transition = $clip['transition'];
                $normalizedClip['transition'] = [
                    'type' => is_string($transition['type'] ?? null) && in_array($transition['type'], ['none', 'fade', 'dissolve'], true)
                        ? $transition['type']
                        : 'none',
                    'duration' => is_numeric($transition['duration'] ?? null)
                        ? min(2.0, max(0.0, (float) $transition['duration']))
                        : 0.0,
                ];
            } else {
                $normalizedClip['transition'] = ['type' => 'none', 'duration' => 0.0];
            }

            if ($type === 'subtitle') {
                $normalizedClip['text'] = is_string($clip['text'] ?? null) ? mb_substr($clip['text'], 0, 500) : '';
            }

            $clips[$index] = $normalizedClip;
        }

        return [
            'tracks' => array_values($tracks),
            'clips' => array_values($clips),
        ];
    }

    /**
     * @param  array<string, mixed>  $clip
     */
    private function volume(array $clip): float
    {
        $volume = is_numeric($clip['volume'] ?? null) ? (float) $clip['volume'] : 1.0;

        return min(2.0, max(0.0, $volume));
    }

    private function fade(mixed $value, float $duration): float
    {
        $fade = is_numeric($value) ? (float) $value : 0.0;

        return min(max(0.0, $duration / 2), max(0.0, $fade));
    }
}
