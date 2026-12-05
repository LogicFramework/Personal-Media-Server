<?php

declare(strict_types=1);

namespace Modules\Playback\Tests\Support;

use Modules\Playback\Services\Hls\ManagedProcess;

final class FakeProcess implements ManagedProcess
{
    public bool $stopped    = false;
    public bool $unkillable = false;
    private ?int $exit      = null;

    public function __construct(private readonly int $id)
    {
    }

    public function finish(int $exitCode): void
    {
        $this->exit = $exitCode;
    }

    public function pid(): int
    {
        return $this->id;
    }

    public function isRunning(): bool
    {
        return ($this->unkillable || ! $this->stopped) && $this->exit === null;
    }

    public function exitCode(): ?int
    {
        return $this->exit;
    }

    public function stop(): void
    {
        $this->stopped = true;
    }
}
