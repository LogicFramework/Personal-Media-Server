<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Runs an external program from an argument array, never through a shell, with a
 * time limit. Refuses to run outside the CLI: PHP-FPM never spawns processes.
 */
final class ProcessRunner
{
    private const MAX_OUTPUT_BYTES = 1_048_576;

    /**
     * @param (Closure(): void)|null $whileWaiting called repeatedly while the program runs;
     *                                             if it throws, the program is killed
     */
    public function __construct(
        private readonly string $sapi = PHP_SAPI,
        private readonly ?Closure $whileWaiting = null,
    ) {
    }

    /**
     * @param non-empty-list<string> $command program followed by its arguments
     */
    public function run(array $command, int $timeoutSeconds): ProcessResult
    {
        if ($this->sapi !== 'cli') {
            throw new LogicException('External processes may only be started by CLI workers.');
        }

        if (! array_is_list($command) || $command === []) {
            throw new InvalidArgumentException('The command must be a non-empty argument list.');
        }

        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if ($process === false) {
            throw new SubtitleException('Could not start ' . $command[0] . '.');
        }

        $output   = [1 => '', 2 => ''];
        $deadline = microtime(true) + $timeoutSeconds;

        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        while ($pipes !== []) {
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                array_map(fclose(...), $pipes);
                proc_close($process);

                throw new SubtitleException(sprintf('%s exceeded the limit of %d s.', $command[0], $timeoutSeconds));
            }

            if ($this->whileWaiting !== null) {
                try {
                    ($this->whileWaiting)();
                } catch (Throwable $e) {
                    proc_terminate($process, 9);
                    array_map(fclose(...), $pipes);
                    proc_close($process);

                    throw $e;
                }
            }

            $read   = $pipes;
            $write  = null;
            $except = null;

            // A signal interrupts the wait with a warning; wait again.
            if (@stream_select($read, $write, $except, 0, 200_000) === false) {
                usleep(10_000);

                continue;
            }

            foreach ($read as $pipe) {
                $number = (int) array_search($pipe, $pipes, true);
                $chunk  = (string) fread($pipe, 65536);

                // Keep draining so the child never blocks, but keep only so much.
                $output[$number] = substr($output[$number] . $chunk, 0, self::MAX_OUTPUT_BYTES);

                if ($chunk === '' && feof($pipe)) {
                    fclose($pipe);
                    unset($pipes[$number]);
                }
            }
        }

        // The pipes can close slightly before the process has exited.
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
            }

            usleep(5_000);
        }

        proc_close($process);

        return new ProcessResult($status['exitcode'], $output[1], $output[2]);
    }
}
