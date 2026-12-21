<?php

declare(strict_types=1);

namespace Modules\Playback\Tests\Support;

use Modules\Playback\Services\Hls\ManagedProcess;
use Modules\Playback\Services\Hls\ProcessLauncher;

final class FakeLauncher implements ProcessLauncher
{
    /** @var list<FakeProcess> */
    public array $processes = [];

    /** @var list<list<string>> */
    public array $commands = [];

    public function start(array $command, string $errorLog): ManagedProcess
    {
        $this->commands[] = $command;

        return $this->processes[] = new FakeProcess(1000 + count($this->processes));
    }
}
