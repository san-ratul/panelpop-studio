<?php

namespace App\Services\Gpu;

use App\AI\Exceptions\ProviderException;

/**
 * Thrown when a GPU-heavy local AI job could not acquire the GPU within its
 * wait window (another MOSS / Wan / VoxCPM2 job was still running).
 */
final class GpuBusyException extends ProviderException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
