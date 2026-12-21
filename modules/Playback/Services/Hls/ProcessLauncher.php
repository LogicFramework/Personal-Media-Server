<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

/**
 * Starts FFmpeg in the background for the stream supervisor, which watches and stops it. A
 * program run to its end, with a time limit, goes through Library's ProcessRunner instead.
 */
interface ProcessLauncher
{
    /**
     * Starts a long-running program without a shell.
     *
     * @param list<string> $command  program followed by its arguments
     * @param string       $errorLog file that receives standard error
     */
    public function start(array $command, string $errorLog): ManagedProcess;
}
