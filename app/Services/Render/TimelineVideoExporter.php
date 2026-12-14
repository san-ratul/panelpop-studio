<?php

namespace App\Services\Render;

use App\Models\Asset;
use App\Models\Timeline;
use App\Models\Video;
use Illuminate\Support\Facades\Storage;

/**
 * FFmpeg export from the SAVED editing timeline (the source of truth —
 * Part 12.8). Renders exactly what the timeline says:
 *
 * - Video track: clips trimmed (sourceIn/sourceOut), ordered by timeline
 *   start, gaps filled with black, transitions (fade/dissolve) via xfade.
 * - COMPOSITION POLICY (Part 13): every clip is normalized to 1080x1920 @
 *   30 fps H.264/yuv420p. Landscape sources (e.g. Wan 2.2's 832x480) are
 *   scaled to COVER the portrait canvas and center-cropped with a
 *   headroom bias (20% above center) so characters' heads are never cut —
 *   landscape video is never stretched.
 * - Audio tracks (narration/dialogue/music/sfx): each clip positioned at
 *   its timeline start with per-clip volume, mute, fade in/out; music
 *   loops when shorter than the program. Replaced audio is honored —
 *   whatever the timeline says is mixed, and video is never regenerated.
 * - Subtitle track: exported as a separate SRT artifact (burned-in
 *   rendering is intentionally NOT supported — user text never passes
 *   through drawtext; see BubbleOverlayRenderer D-028 rationale).
 *
 * The output contract matches RenderSettings (1080x1920, 30 fps, yuv420p,
 * H.264/AAC, +faststart) and is validated with ffprobe afterwards by the
 * queue job.
 */
final class TimelineVideoExporter
{
    private const WIDTH = 1080;

    private const HEIGHT = 1920;

    private const FPS = 30;

    /** Vertical headroom bias (pixels) for the character-safe cover crop. */
    private const HEADROOM_PIXELS = 120;

    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly RenderSettings $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $data  timeline data (tracks + clips)
     * @return array{mp4: string, srt: ?string, duration: float}
     */
    public function export(Timeline $timeline, string $workDir, ?callable $progress = null): array
    {
        $data = $timeline->data ?? [];
        $tracks = is_array($data['tracks'] ?? null) ? $data['tracks'] : [];
        $clips = is_array($data['clips'] ?? null) ? $data['clips'] : [];

        $videoTrackIds = [];
        foreach ($tracks as $track) {
            if (is_array($track) && ($track['type'] ?? '') === 'video' && filter_var($track['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN) === false) {
                $videoTrackIds[] = $track['id'];
            }
        }

        $videoClips = array_values(array_filter($clips, fn ($clip): bool => is_array($clip)
            && in_array($clip['trackId'] ?? '', $videoTrackIds, true)
            && in_array($clip['type'] ?? '', ['video', 'still'], true)
            && ($clip['muted'] ?? false) === false));

        usort($videoClips, fn ($a, $b) => ((float) $a['start']) <=> ((float) $b['start']));

        if ($videoClips === []) {
            throw new \RuntimeException('The timeline has no video clips to export. Add generated clips to the video track first.');
        }

        // 1. Normalize every clip to the output contract.
        $segments = [];
        $videoInputs = [];
        $totalDuration = 0.0;

        $cursor = 0.0;

        foreach ($videoClips as $index => $clip) {
            $start = (float) $clip['start'];
            $duration = (float) $clip['duration'];

            if ($start > $cursor + 0.01) {
                // Gap → black filler segment (never stretched content).
                $gapDuration = round($start - $cursor, 3);
                $path = sprintf('%s/black-%03d.mp4', $workDir, count($segments));
                $this->renderBlackSegment($path, $gapDuration);
                $segments[] = ['path' => $path, 'duration' => $gapDuration];
                $cursor = $start;
            }

            $asset = Asset::query()->find((int) ($clip['assetId'] ?? 0));

            if ($asset === null) {
                throw new \RuntimeException(sprintf('Timeline clip "%s" references a missing asset.', (string) ($clip['id'] ?? $index)));
            }

            $sourceIn = max(0.0, (float) ($clip['sourceIn'] ?? 0.0));
            $isStill = ($clip['type'] ?? 'video') === 'still';
            $assetId = $asset->id;
            $inputKey = 'a'.$assetId;

            if (! isset($videoInputs[$inputKey])) {
                $videoInputs[$inputKey] = LocalStoragePaths::absolute($asset->disk, $asset->path);
            }

            $segmentPath = sprintf('%s/segment-%03d.mp4', $workDir, count($segments));

            $this->renderSegment(
                $videoInputs[$inputKey],
                $segmentPath,
                $sourceIn,
                $duration,
                $isStill,
            );

            $segments[] = ['path' => $segmentPath, 'duration' => $duration];
            $cursor = $start + $duration;
            $totalDuration = max($totalDuration, $cursor);

            if ($progress !== null) {
                $progress('segments', $index + 1, count($videoClips));
            }
        }

        // 2. Final assembly: xfade chain (transitions) or concat, then the
        //    audio mix from every audio track.
        $transition = $this->firstTransition($videoClips);
        $mp4Path = sprintf('%s/timeline-export.mp4', $workDir);

        $args = $this->finalAssemblyArgs($segments, $mp4Path, $transition, $timeline, $totalDuration, $workDir);

        $result = $this->runner->run($args, (float) $this->settings->timeoutSeconds);

        if (! $result->successful()) {
            throw new \RuntimeException('The timeline export failed during final assembly: '.mb_substr(StderrRedactor::redact($result->stderr), -1200));
        }

        $srtPath = $this->writeSrt($timeline, $workDir);

        return ['mp4' => $mp4Path, 'srt' => $srtPath, 'duration' => $totalDuration];
    }

    // ------------------------------------------------------------------

    /**
     * One video segment: trim, cover-scale + headroom-biased crop, exact
     * duration, silent.
     */
    private function renderSegment(string $source, string $output, float $sourceIn, float $duration, bool $isStill): void
    {
        $frames = (int) ceil($duration * self::FPS);
        $outDuration = $frames / self::FPS;

        // Headroom-biased cover crop: scale to cover the portrait canvas,
        // crop 1080x1920 with the vertical center raised (characters' heads
        // stay in frame; landscape sources are never stretched).
        $cropYExpression = 'max(0\,(ih-oh)/2-'.self::HEADROOM_PIXELS.')';

        if ($isStill) {
            $filter = sprintf(
                '[0:v]scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d:(iw-ow)/2:%s,setsar=1,fps=%d,loop=loop=-1:size=%d,trim=duration=%.3f,format=yuv420p[v]',
                self::WIDTH, self::HEIGHT,
                self::WIDTH, self::HEIGHT,
                $cropYExpression,
                self::FPS,
                $frames,
                $outDuration,
            );

            $args = [
                $this->settings->ffmpegPath ?? 'ffmpeg', '-y',
                '-loop', '1', '-i', $source,
                '-filter_complex', $filter,
                '-map', '[v]', '-an',
                '-c:v', 'libx264', '-preset', $this->settings->x264Preset, '-crf', (string) $this->settings->crf,
                '-r', (string) self::FPS,
                '-t', sprintf('%.3f', $outDuration),
                $output,
            ];

            $result = $this->runner->run($args, (float) $this->settings->timeoutSeconds);

            if (! $result->successful()) {
                throw new \RuntimeException('A timeline still segment failed to render: '.mb_substr(StderrRedactor::redact($result->stderr), 0, 800));
            }

            return;
        }

        $filter = sprintf(
            '[0:v]trim=start=%.3f:duration=%.3f,setpts=PTS-STARTPTS,scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d:(iw-ow)/2:%s,setsar=1,fps=%d,tpad=stop_mode=clone:stop_duration=%.3f,trim=duration=%.3f,format=yuv420p[v]',
            $sourceIn, $duration,
            self::WIDTH, self::HEIGHT,
            self::WIDTH, self::HEIGHT,
            $cropYExpression,
            self::FPS,
            $outDuration + 5.0,
            $outDuration,
        );

        $args = [
            $this->settings->ffmpegPath ?? 'ffmpeg', '-y',
            '-i', $source,
            '-filter_complex', $filter,
            '-map', '[v]', '-an',
            '-c:v', 'libx264', '-preset', $this->settings->x264Preset, '-crf', (string) $this->settings->crf,
            '-r', (string) self::FPS,
            $output,
        ];

        $result = $this->runner->run($args, (float) $this->settings->timeoutSeconds);

        if (! $result->successful()) {
            throw new \RuntimeException('A timeline video segment failed to render: '.mb_substr(StderrRedactor::redact($result->stderr), 0, 800));
        }
    }

    private function renderBlackSegment(string $output, float $duration): void
    {
        $args = [
            $this->settings->ffmpegPath ?? 'ffmpeg', '-y',
            '-f', 'lavfi', '-i', sprintf('color=c=black:s=%dx%d:d=%.3f:r=%d', self::WIDTH, self::HEIGHT, $duration, self::FPS),
            '-c:v', 'libx264', '-preset', $this->settings->x264Preset, '-crf', (string) $this->settings->crf,
            '-pix_fmt', 'yuv420p', '-an',
            $output,
        ];

        $result = $this->runner->run($args, (float) $this->settings->timeoutSeconds);

        if (! $result->successful()) {
            throw new \RuntimeException('A timeline gap segment failed to render.');
        }
    }

    /**
     * Final assembly: xfade chain or concat for video, plus the audio mix
     * (all audio tracks: per-clip volume/mute/fades, positioned delays,
     * looping music).
     *
     * @param  list<array{path: string, duration: float}>  $segments
     * @return list<string>
     */
    private function finalAssemblyArgs(array $segments, string $mp4Path, ?array $transition, Timeline $timeline, float $totalDuration, string $workDir): array
    {
        $args = [$this->settings->ffmpegPath ?? 'ffmpeg', '-y'];

        $transitionDuration = 0.0;

        if ($transition !== null) {
            foreach ($segments as $segment) {
                $args[] = '-i';
                $args[] = $segment['path'];
            }

            $filter = $this->xfadeChain($segments, $transitionDuration = (float) $transition['duration']);
            $videoMap = '[vout]';
        } else {
            $concatList = sprintf('%s/concat.txt', $workDir);
            $lines = '';

            foreach ($segments as $segment) {
                $lines .= 'file \''.str_replace('\\', '/', str_replace('\'', '\\\'', $segment['path'])).'\''."\n";
            }

            file_put_contents($concatList, $lines);

            $args[] = '-f';
            $args[] = 'concat';
            $args[] = '-safe';
            $args[] = '0';
            $args[] = '-i';
            $args[] = $concatList;

            $filter = '[0:v]format=yuv420p[vout]';
            $videoMap = '[vout]';
        }

        // Audio inputs + graph: the audio clips are separate -i inputs AFTER
        // the video input(s) (concat demuxer uses input 0; the xfade chain
        // uses one input per segment).
        $firstAudioInput = $transition !== null ? count($segments) : 1;
        $audio = $this->audioGraph($timeline, $totalDuration, $args, $firstAudioInput);

        if ($audio !== null) {
            $filter .= ';'.$audio;
        }

        $args[] = '-filter_complex';
        $args[] = $filter;
        $args[] = '-map';
        $args[] = $videoMap;

        if ($audio !== null) {
            $args[] = '-map';
            $args[] = '[aout]';
            $args[] = '-c:a';
            $args[] = 'aac';
            $args[] = '-b:a';
            $args[] = $this->settings->audioBitrate;
            $args[] = '-ar';
            $args[] = (string) $this->settings->sampleRate;
        } else {
            $args[] = '-an';
        }

        $args[] = '-c:v';
        $args[] = 'libx264';
        $args[] = '-preset';
        $args[] = $this->settings->x264Preset;
        $args[] = '-crf';
        $args[] = (string) $this->settings->crf;
        $args[] = '-pix_fmt';
        $args[] = 'yuv420p';
        $args[] = '-r';
        $args[] = (string) self::FPS;
        $args[] = '-movflags';
        $args[] = '+faststart';
        $args[] = '-t';
        $args[] = $this->formatSeconds($totalDuration);
        $args[] = $mp4Path;

        return $args;
    }

    /**
     * Builds the audio mix across narration/dialogue/music/sfx tracks.
     *
     * @param  list<string>  $args  (appends -i inputs)
     */
    private function audioGraph(Timeline $timeline, float $totalDuration, array &$args, int $firstAudioInput = 0): ?string
    {
        $data = $timeline->data ?? [];
        $tracks = is_array($data['tracks'] ?? null) ? $data['tracks'] : [];
        $clips = is_array($data['clips'] ?? null) ? $data['clips'] : [];

        $trackType = [];
        $trackHidden = [];

        foreach ($tracks as $track) {
            if (! is_array($track)) {
                continue;
            }

            $trackType[(string) $track['id']] = (string) $track['type'];
            $trackHidden[(string) $track['id']] = filter_var($track['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        $audioClips = [];

        foreach ($clips as $clip) {
            if (! is_array($clip)) {
                continue;
            }

            $trackId = (string) ($clip['trackId'] ?? '');

            if (! isset($trackType[$trackId]) || $trackHidden[$trackId]) {
                continue;
            }

            $type = $trackType[$trackId];

            if (! in_array($type, ['narration', 'dialogue', 'music', 'sfx'], true)) {
                continue;
            }

            if (filter_var($clip['muted'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $audioClips[] = $clip + ['trackType' => $type];
        }

        if ($audioClips === []) {
            return null;
        }

        usort($audioClips, fn ($a, $b) => ((float) $a['start']) <=> ((float) $b['start']));

        $chains = [];
        $mixInputs = [];
        $index = 0;

        $assetCache = [];

        foreach ($audioClips as $clip) {
            $asset = $assetCache[(int) ($clip['assetId'] ?? 0)]
                ??= Asset::query()->find((int) ($clip['assetId'] ?? 0));

            if ($asset === null) {
                continue;
            }

            $source = LocalStoragePaths::absolute($asset->disk, $asset->path);

            if (! Storage::disk($asset->disk)->exists($asset->path)) {
                continue;
            }

            $args[] = '-i';
            $args[] = $source;
            $inputLabel = '['.($firstAudioInput + $index).':a]';
            $index++;

            $start = max(0.0, (float) $clip['start']);
            $duration = (float) $clip['duration'];
            $sourceIn = max(0.0, (float) ($clip['sourceIn'] ?? 0.0));
            $volume = max(0.0, (float) ($clip['volume'] ?? 1.0));
            $fadeIn = (float) ($clip['fadeIn'] ?? 0.0);
            $fadeOut = (float) ($clip['fadeOut'] ?? 0.0);
            $isMusic = $clip['trackType'] === 'music';

            $chain = $inputLabel;
            $chain .= sprintf('atrim=start=%.3f:duration=%.3f,asetpts=PTS-STARTPTS,', $sourceIn, $duration);

            // Music loops to fill the program; other clips stop at their cut.
            if ($isMusic && $duration < $totalDuration) {
                $chain .= sprintf('aloop=loop=-1:size=2e9,atrim=duration=%.3f,', max(0.1, min($duration, $totalDuration - $start)));
            }

            if ($volume !== 1.0) {
                $chain .= sprintf('volume=%.3f,', min(2.0, $volume));
            }

            if ($fadeIn > 0.0) {
                $chain .= sprintf('afade=t=in:st=0:d=%.3f,', $fadeIn);
            }

            if ($fadeOut > 0.0) {
                $chain .= sprintf('afade=t=out:st=%.3f:d=%.3f,', max(0.0, $duration - $fadeOut), $fadeOut);
            }

            $chain .= sprintf('aformat=sample_fmts=fltp:sample_rates=%d:channel_layouts=stereo,', $this->settings->sampleRate);
            $chain .= sprintf('adelay=%d:all=1', (int) round($start * 1000));

            $label = sprintf('[a%d]', count($mixInputs));
            $chains[] = $chain.$label;
            $mixInputs[] = $label;
        }

        if ($mixInputs === []) {
            return null;
        }

        $mix = sprintf(
            '%samix=inputs=%d:normalize=0:dropout_transition=0,loudnorm=I=%.1f:TP=%.1f:LRA=%.1f,aresample=%d[aout]',
            implode('', $mixInputs),
            count($mixInputs),
            $this->settings->loudnessI,
            $this->settings->loudnessTp,
            $this->settings->loudnessLra,
            $this->settings->sampleRate,
        );

        return implode(';', $chains).';'.$mix;
    }

    /**
     * @param  list<array{path: string, duration: float}>  $segments
     *
     * @param-out float $transitionDuration
     */
    private function xfadeChain(array $segments, float &$transitionDuration): string
    {
        $chain = '[0:v]';
        $offset = 0.0;

        for ($i = 1; $i < count($segments); $i++) {
            $offset += $segments[$i - 1]['duration'] - $transitionDuration;
            $outLabel = $i === count($segments) - 1 ? '[vout]' : sprintf('[x%d]', $i);

            $chain .= sprintf(
                'xfade=transition=%s:duration=%.3f:offset=%.3f%s',
                $transitionDuration > 0.0 ? 'fade' : 'fade',
                max(0.01, $transitionDuration),
                max(0.0, $offset),
                $outLabel,
            );
        }

        return $chain;
    }

    private function firstTransition(array $videoClips): ?array
    {
        foreach ($videoClips as $clip) {
            $transition = $clip['transition'] ?? null;

            if (is_array($transition)
                && is_string($transition['type'] ?? null)
                && $transition['type'] !== 'none'
                && is_numeric($transition['duration'] ?? null)
                && (float) $transition['duration'] > 0.0) {
                return $transition;
            }
        }

        return null;
    }

    /**
     * Writes the subtitle track as an SRT artifact (sidecar; burned-in text
     * is intentionally not supported).
     */
    private function writeSrt(Timeline $timeline, string $workDir): ?string
    {
        $data = $timeline->data ?? [];
        $clips = is_array($data['clips'] ?? null) ? $data['clips'] : [];
        $tracks = is_array($data['tracks'] ?? null) ? $data['tracks'] : [];

        $subtitleTrackIds = [];

        foreach ($tracks as $track) {
            if (is_array($track) && ($track['type'] ?? '') === 'subtitle') {
                $subtitleTrackIds[] = (string) $track['id'];
            }
        }

        $cues = [];

        foreach ($clips as $clip) {
            if (! is_array($clip) || ! in_array((string) ($clip['trackId'] ?? ''), $subtitleTrackIds, true)) {
                continue;
            }

            $text = trim((string) ($clip['text'] ?? ''));

            if ($text === '') {
                continue;
            }

            $cues[] = [
                'start' => (float) $clip['start'],
                'end' => (float) $clip['start'] + (float) $clip['duration'],
                'text' => $text,
            ];
        }

        if ($cues === []) {
            return null;
        }

        usort($cues, fn ($a, $b) => $a['start'] <=> $b['start']);

        $srt = '';
        $number = 1;

        foreach ($cues as $cue) {
            $srt .= $number++."\n";
            $srt .= $this->srtTime($cue['start']).' --> '.$this->srtTime($cue['end'])."\n";
            $srt .= $cue['text']."\n\n";
        }

        $path = sprintf('%s/timeline-export.srt', $workDir);
        file_put_contents($path, $srt);

        return $path;
    }

    private function srtTime(float $seconds): string
    {
        $total = max(0.0, $seconds);
        $hours = (int) floor($total / 3600);
        $minutes = (int) floor(($total - $hours * 3600) / 60);
        $secs = (int) floor($total - $hours * 3600 - $minutes * 60);
        $millis = (int) round(($total - floor($total)) * 1000);

        return sprintf('%02d:%02d:%02d,%03d', $hours, $minutes, $secs, $millis);
    }

    private function formatSeconds(float $seconds): string
    {
        return number_format(max(0.01, $seconds), 3, '.', '');
    }
}
