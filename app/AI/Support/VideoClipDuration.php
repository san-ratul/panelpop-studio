<?php

namespace App\AI\Support;

/**
 * Clip-length selection shared by every video adapter and the scene-video
 * job: the supported length that is nearest to (≥) the scene duration — the
 * render holds the last frame for any shortfall — else the longest supported
 * length. One implementation so billing, estimation and the provider payload
 * can never disagree about which clip will be created.
 */
final class VideoClipDuration
{
    /**
     * @param  list<int>|null  $durations  the model's supported clip lengths
     * @param  list<int>  $fallback  used when $durations is not a usable list
     */
    public static function resolve(int $wantedSeconds, ?array $durations, array $fallback): int
    {
        $supported = array_values(array_filter(
            is_array($durations) ? $durations : $fallback,
            is_int(...),
        ));

        if ($supported === []) {
            $supported = $fallback;
        }

        sort($supported);

        foreach ($supported as $duration) {
            if ($duration >= $wantedSeconds) {
                return $duration;
            }
        }

        return (int) end($supported);
    }
}
