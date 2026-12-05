<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

interface ManagedProcess
{
    public function pid(): int;

    public function isRunning(): bool;

    /** Null while running. */
    public function exitCode(): ?int;

    /**
     * Asks the program to end, then kills it. It can still be running afterwards
     * when the kernel cannot end it yet.
     */
    public function stop(): void;
}
