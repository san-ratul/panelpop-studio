<?php

namespace App\Services\Render;

/**
 * FFprobe validation of a Video Editor timeline export (Part 12.8/13):
 * MP4 container, H.264 video, yuv420p, 1080x1920, ~30 fps, AAC audio when
 * audio is present, moov before mdat (+faststart). Returns a list of
 * violations — empty means the export meets the contract.
 */
final class TimelineExportValidator
{
    private const WIDTH = 1080;

    private const HEIGHT = 1920;

    private const FPS = 30;

    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly RenderSettings $settings,
    ) {}

    /**
     * @return list<string>
     */
    public function violations(string $absolutePath, bool $expectAudio, float $expectedDurationSeconds): array
    {
        $probeBinary = $this->settings->ffprobePath;

        if (! is_string($probeBinary) || $probeBinary === '' || ! is_file($probeBinary)) {
            return ['FFprobe is not configured (FFPROBE_BINARY); the export cannot be validated.'];
        }

        $result = $this->runner->run([
            $probeBinary,
            '-v', 'error',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $absolutePath,
        ], (float) $this->settings->probeTimeoutSeconds);

        if (! $result->successful()) {
            return ['The exported file could not be inspected with FFprobe.'];
        }

        $payload = json_decode($result->stdout, true);

        if (! is_array($payload)) {
            return ['FFprobe returned an unparseable report.'];
        }

        $violations = [];
        $streams = is_array($payload['streams'] ?? null) ? $payload['streams'] : [];
        $format = is_array($payload['format'] ?? null) ? $payload['format'] : [];

        $videoStream = null;
        $audioStream = null;

        foreach ($streams as $stream) {
            if (! is_array($stream)) {
                continue;
            }

            if (($stream['codec_type'] ?? '') === 'video' && $videoStream === null) {
                $videoStream = $stream;
            }

            if (($stream['codec_type'] ?? '') === 'audio' && $audioStream === null) {
                $audioStream = $stream;
            }
        }

        if ($videoStream === null) {
            return ['The exported file has no video stream.'];
        }

        if (($videoStream['codec_name'] ?? '') !== 'h264') {
            $violations[] = 'The video codec is not H.264.';
        }

        if ((int) ($videoStream['width'] ?? 0) !== self::WIDTH || (int) ($videoStream['height'] ?? 0) !== self::HEIGHT) {
            $violations[] = sprintf(
                'The export is %sx%s instead of the required %dx%d.',
                (string) ($videoStream['width'] ?? '?'),
                (string) ($videoStream['height'] ?? '?'),
                self::WIDTH,
                self::HEIGHT,
            );
        }

        if ((string) ($videoStream['pix_fmt'] ?? '') !== 'yuv420p') {
            $violations[] = 'The pixel format is not yuv420p.';
        }

        $fps = $this->frameRate($videoStream['avg_frame_rate'] ?? null);

        if ($fps !== null && abs($fps - self::FPS) > 0.5) {
            $violations[] = sprintf('The frame rate is %.2f instead of %d.', $fps, self::FPS);
        }

        if ($expectAudio && $audioStream === null) {
            $violations[] = 'The timeline has audio clips, but the export has no audio stream.';
        }

        if ($audioStream !== null && ($audioStream['codec_name'] ?? '') !== 'aac') {
            $violations[] = 'The audio codec is not AAC.';
        }

        $duration = is_numeric($format['duration'] ?? null) ? (float) $format['duration'] : null;

        if ($duration !== null && $expectedDurationSeconds > 0
            && abs($duration - $expectedDurationSeconds) > max(2.0, $expectedDurationSeconds * 0.05)) {
            $violations[] = sprintf(
                'The export duration (%.2fs) does not match the timeline (%.2fs).',
                $duration,
                $expectedDurationSeconds,
            );
        }

        if (! $this->moovBeforeMdat($absolutePath)) {
            $violations[] = 'The MP4 is not fast-start enabled (moov after mdat).';
        }

        return $violations;
    }

    private function frameRate(mixed $avgFrameRate): ?float
    {
        if (! is_string($avgFrameRate) || $avgFrameRate === '' || $avgFrameRate === '0/0') {
            return null;
        }

        $parts = explode('/', $avgFrameRate);

        if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1]) && (float) $parts[1] !== 0.0) {
            return (float) $parts[0] / (float) $parts[1];
        }

        return is_numeric($avgFrameRate) ? (float) $avgFrameRate : null;
    }

    /**
     * Walks the first MP4 boxes: fast-start requires moov before mdat.
     */
    private function moovBeforeMdat(string $absolutePath): bool
    {
        $handle = fopen($absolutePath, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $offset = 0;
            $size = filesize($absolutePath) ?: 0;

            while ($offset + 8 <= $size && $offset < 5 * 1024 * 1024) {
                fseek($handle, $offset);
                $header = fread($handle, 8);

                if ($header === false || strlen($header) < 8) {
                    break;
                }

                $boxSize = unpack('N', substr($header, 0, 4))[1];
                $boxType = substr($header, 4, 4);

                if ($boxSize < 8) {
                    break;
                }

                if ($boxType === 'moov') {
                    return true;
                }

                if ($boxType === 'mdat') {
                    return false;
                }

                $offset += $boxSize;
            }

            return false;
        } finally {
            fclose($handle);
        }
    }
}
