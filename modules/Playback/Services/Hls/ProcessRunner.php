<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

interface ProcessRunner
{
    /**
     * Starts a long-running program without a shell.
     *
     * @param list<string> $command  program followed by its arguments
     * @param string       $errorLog file that receives standard error
     */
    public function start(array $command, string $errorLog): ManagedProcess;
}
