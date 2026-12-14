<?php

namespace App\AI\LipSync;

/**
 * Audio-driven lip-sync adapter contract (Part 9). Implementations talk to
 * a local inference service for a maintained model (e.g. MuseTalk) that
 * animates the character's face in the scene video against dialogue audio.
 */
interface LipSyncProvider
{
    /**
     * @return array{available: bool, info: string}
     */
    public function health(): array;

    /**
     * Synchronous processing for one clip (local service; sub-minute
     * inference for short clips). Returns the processed video bytes.
     *
     * @return array{bytes: string, mime: string}
     */
    public function process(string $videoDisk, string $videoPath, string $audioDisk, string $audioPath): array;
}
