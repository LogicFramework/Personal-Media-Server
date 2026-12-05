<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

final class SystemProcess implements ManagedProcess
{
    private const SIGTERM     = 15;
    private const SIGKILL     = 9;
    private const GRACE_STEPS = 40; // 40 x 50 ms

    private readonly int $pid;
    private ?int $exitCode = null;

    /**
     * @param resource $handle
     */
    public function __construct(private $handle)
    {
        $this->pid = proc_get_status($handle)['pid'];
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function isRunning(): bool
    {
        if ($this->exitCode !== null) {
            return false;
        }

        $status = proc_get_status($this->handle);

        if ($status['running']) {
            return true;
        }

        $this->exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
        proc_close($this->handle);

        return false;
    }

    public function exitCode(): ?int
    {
        return $this->isRunning() ? null : $this->exitCode;
    }

    public function stop(): void
    {
        if (! $this->isRunning()) {
            return;
        }

        proc_terminate($this->handle, self::SIGTERM);

        for ($step = 0; $step < self::GRACE_STEPS; $step++) {
            if (! $this->isRunning()) {
                return;
            }

            usleep(50_000);
        }

        proc_terminate($this->handle, self::SIGKILL);

        while ($this->isRunning()) {
            usleep(10_000);
        }
    }
}
