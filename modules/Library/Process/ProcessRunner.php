<?php

declare(strict_types=1);

namespace Modules\Library\Process;

/**
 * Runs an external binary. The seam that lets tests fake FFprobe and GuessIt.
 */
interface ProcessRunner
{
    /**
     * @param list<string> $command Binary followed by its arguments. Never interpreted by a shell.
     *
     * @throws ProcessException when the process cannot be started.
     */
    public function run(
        array $command,
        string $input = '',
        float $timeoutSeconds = 60.0,
        int $maxOutputBytes = 16_777_216,
    ): ProcessResult;
}
