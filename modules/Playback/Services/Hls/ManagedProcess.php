<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

interface ManagedProcess
{
    public function pid(): int;

    public function isRunning(): bool;

    /** Null while running. */
    public function exitCode(): ?int;

    public function stop(): void;
}
