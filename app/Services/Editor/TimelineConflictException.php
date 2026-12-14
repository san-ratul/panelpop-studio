<?php

namespace App\Services\Editor;

use RuntimeException;

/**
 * Optimistic-locking conflict: another save landed between the client's
 * load and its save. The client must reload and re-apply.
 */
final class TimelineConflictException extends RuntimeException
{
    public function __construct(
        public readonly int $currentVersion,
    ) {
        parent::__construct('The timeline was updated by another save.');
    }
}
