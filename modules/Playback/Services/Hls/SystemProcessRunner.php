<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use RuntimeException;

/**
 * CLI only: PHP-FPM never runs external processes.
 */
final class SystemProcessRunner implements ProcessRunner
{
    public function start(array $command, string $errorLog): ManagedProcess
    {
        // An array command is executed directly; no shell parses it.
        $handle = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', $errorLog, 'w'],
        ], $pipes);

        if ($handle === false) {
            throw new RuntimeException('Could not start ' . basename($command[0]) . '.');
        }

        return new SystemProcess($handle);
    }
}
