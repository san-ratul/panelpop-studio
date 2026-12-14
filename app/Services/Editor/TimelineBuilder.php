<?php

namespace App\Services\Editor;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\Timeline;
use App\Models\Video;
use App\Services\AudioDurationProbe;
use Illuminate\Support\Str;

/**
 * Builds the INITIAL editing timeline from a video's generated content:
 * scene clips in scene order on the video track, narration/dialogue audio
 * positioned at their scene starts, music/sfx assets, and subtitles from
 * the narration text. Non-destructive: generated media is referenced, never
 * moved or rewritten; editing never overwrites the originals.
 */
final class TimelineBuilder
{
    public function ensureForVideo(Video $video): Timeline
    {
        $timeline = Timeline::query()->firstOrCreate(
            ['video_id' => $video->id],
            ['data' => $this->buildData($video), 'version' => 1],
        );

        return $timeline;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildData(Video $video): array
    {
        $videoTrack = ['id' => $this->trackId('v'), 'type' => 'video', 'name' => 'Video', 'order' => 0];
        $narrationTrack = ['id' => $this->trackId('nar'), 'type' => 'narration', 'name' => 'Narration', 'order' => 1];
        $dialogueTrack = ['id' => $this->trackId('dlg'), 'type' => 'dialogue', 'name' => 'Dialogue', 'order' => 2];
        $musicTrack = ['id' => $this->trackId('mus'), 'type' => 'music', 'name' => 'Music', 'order' => 3];
        $sfxTrack = ['id' => $this->trackId('sfx'), 'type' => 'sfx', 'name' => 'Sound effects', 'order' => 4];
        $subtitleTrack = ['id' => $this->trackId('sub'), 'type' => 'subtitle', 'name' => 'Subtitles', 'order' => 5];

        $clips = [];
        $cursor = 0.0;

        foreach ($video->scenes()->orderBy('number')->get() as $scene) {
            $sceneStart = $cursor;
            $sceneDuration = (float) $scene->duration_seconds;

            if ($scene->videoAsset !== null && $scene->videoAsset->status->value === 'ready') {
                $clips[] = $this->videoClip($videoTrack['id'], $scene->videoAsset, $sceneStart, $sceneDuration, $scene->number);
            } elseif ($scene->imageAsset !== null) {
                $clips[] = $this->stillClip($videoTrack['id'], $scene->imageAsset, $sceneStart, $sceneDuration, $scene->number);
            }

            if ($scene->narrationAudioAsset !== null) {
                $clips[] = $this->audioClip($narrationTrack['id'], $scene->narrationAudioAsset, $sceneStart, 'narration', 'Scene '.$scene->number.' narration');
            }

            foreach ($scene->dialogueLines as $line) {
                if ($line->audioAsset !== null) {
                    $clips[] = $this->audioClip($dialogueTrack['id'], $line->audioAsset, $sceneStart, 'dialogue', ($line->character?->name ?? 'Narrator').': '.mb_substr($line->text, 0, 80));
                }
            }

            $subtitleText = $scene->narration_text ?? null;

            if (is_string($subtitleText) && trim($subtitleText) !== '') {
                $clips[] = [
                    'id' => $this->clipId(),
                    'trackId' => $subtitleTrack['id'],
                    'type' => 'subtitle',
                    'assetId' => null,
                    'start' => round($sceneStart, 3),
                    'duration' => round(min($sceneDuration, max(1.0, mb_strlen($subtitleText) / 15)), 3),
                    'text' => mb_substr($subtitleText, 0, 300),
                    'volume' => 1.0,
                    'muted' => false,
                    'fadeIn' => 0.0,
                    'fadeOut' => 0.0,
                    'label' => 'Scene '.$scene->number,
                ];
            }

            $cursor += $sceneDuration;
        }

        $music = $video->project->assets()
            ->where('type', AssetType::Music->value)
            ->where('status', 'ready')
            ->first();

        if ($music !== null) {
            $clips[] = $this->audioClip($musicTrack['id'], $music, 0.0, 'music', $music->original_filename ?? 'Music');
        }

        $sfxAssets = $video->project->assets()
            ->where('type', AssetType::Sfx->value)
            ->where('status', 'ready')
            ->get();

        foreach ($sfxAssets as $index => $asset) {
            $clips[] = $this->audioClip($sfxTrack['id'], $asset, $index * 1.0, 'sfx', $asset->original_filename ?? 'SFX');
        }

        return [
            'tracks' => [$videoTrack, $narrationTrack, $dialogueTrack, $musicTrack, $sfxTrack, $subtitleTrack],
            'clips' => $clips,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function videoClip(string $trackId, Asset $asset, float $start, float $duration, int $sceneNumber): array
    {
        return [
            'id' => $this->clipId(),
            'trackId' => $trackId,
            'type' => 'video',
            'assetId' => $asset->id,
            'start' => round($start, 3),
            'sourceIn' => 0.0,
            'sourceOut' => null,
            'duration' => round($duration, 3),
            'volume' => 1.0,
            'muted' => false,
            'fadeIn' => 0.0,
            'fadeOut' => 0.0,
            'transition' => ['type' => 'none', 'duration' => 0.0],
            'label' => 'Scene '.$sceneNumber,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stillClip(string $trackId, Asset $asset, float $start, float $duration, int $sceneNumber): array
    {
        $clip = $this->videoClip($trackId, $asset, $start, $duration, $sceneNumber);
        $clip['type'] = 'still';

        return $clip;
    }

    /**
     * @return array<string, mixed>
     */
    private function audioClip(string $trackId, Asset $asset, float $start, string $type, string $label): array
    {
        return [
            'id' => $this->clipId(),
            'trackId' => $trackId,
            'type' => $type,
            'assetId' => $asset->id,
            'start' => round($start, 3),
            'sourceIn' => 0.0,
            'sourceOut' => null,
            'duration' => $this->audioDuration($asset),
            'volume' => 1.0,
            'muted' => false,
            'fadeIn' => 0.0,
            'fadeOut' => 0.0,
            'label' => mb_substr($label, 0, 120),
        ];
    }

    private function audioDuration(Asset $asset): float
    {
        $durationMs = $asset->meta['duration_ms'] ?? null;

        if (is_numeric($durationMs) && (int) $durationMs > 0) {
            return round(((int) $durationMs) / 1000, 3);
        }

        $duration = app(AudioDurationProbe::class)->measure($asset->disk, $asset->path)['duration_ms'];

        if ($duration !== null) {
            return round($duration / 1000, 3);
        }

        return 3.0;
    }

    private function clipId(): string
    {
        return 'c'.strtolower(Str::ulid());
    }

    private function trackId(string $prefix): string
    {
        return 't'.$prefix.strtolower(Str::ulid());
    }
}
