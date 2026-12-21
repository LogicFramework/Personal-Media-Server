<?php

declare(strict_types=1);

namespace Modules\Library\Process;

use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * proc_open with an argument array: no shell is involved. CLI only, because
 * PHP-FPM never runs external processes.
 */
final class NativeProcessRunner implements ProcessRunner
{
    private const CHUNK = 65536;

    /** Only the start of stderr is useful; the rest is read and discarded. */
    private const MAX_ERROR_BYTES = 65536;

    /** Consecutive failures of stream_select() that mean more than a passing signal. */
    private const MAX_FAILED_WAITS = 50;

    /**
     * @param (Closure(): void)|null $whileWaiting called repeatedly while a program runs, for
     *                                             example to tell the job queue the job is alive;
     *                                             if it throws, the program is killed
     */
    public function __construct(
        private readonly string $sapi = PHP_SAPI,
        private readonly ?Closure $whileWaiting = null,
    ) {
    }

    public function run(
        array $command,
        string $input = '',
        float $timeoutSeconds = 60.0,
        int $maxOutputBytes = 16_777_216,
    ): ProcessResult {
        if (! in_array($this->sapi, ['cli', 'phpdbg'], true)) {
            throw new LogicException('External processes may only be run by CLI workers.');
        }

        if ($command === [] || ! array_is_list($command)) {
            throw new InvalidArgumentException('The command must be a non-empty list of arguments.');
        }

        $error = '';
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });

        try {
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        } finally {
            restore_error_handler();
        }

        if (! is_resource($process)) {
            throw new ProcessException(sprintf('Could not start %s. %s', $command[0], $error));
        }

        try {
            return $this->communicate($process, $pipes, $input, $timeoutSeconds, $maxOutputBytes);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }

            proc_close($process);
        }
    }

    /**
     * Feeds stdin and drains stdout and stderr together, so that no full pipe
     * can block the child.
     *
     * @param resource             $process
     * @param array<int, resource> $pipes
     */
    private function communicate(
        $process,
        array &$pipes,
        string $input,
        float $timeoutSeconds,
        int $maxOutputBytes,
    ): ProcessResult {
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        $deadline    = microtime(true) + $timeoutSeconds;
        $output      = [1 => '', 2 => ''];
        $open        = [1 => $pipes[1], 2 => $pipes[2]];
        $written     = 0;
        $stdin       = $pipes[0];
        $failedWaits = 0;

        if ($input === '') {
            fclose($stdin);
            $stdin = null;
        }

        while ($open !== []) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                return new ProcessResult(-1, $output[1], $output[2], timedOut: true);
            }

            if ($this->whileWaiting !== null) {
                // run() kills the program when this throws.
                ($this->whileWaiting)();
            }

            $read   = array_values($open);
            $write  = $stdin === null ? [] : [$stdin];
            $except = [];

            // A signal, for example the worker being told to stop, interrupts the
            // wait with a warning. Waiting again is right; the deadline still holds.
            if (@stream_select($read, $write, $except, 0, (int) (min($remaining, 0.2) * 1_000_000)) === false) {
                if (++$failedWaits > self::MAX_FAILED_WAITS) {
                    throw new ProcessException('Waiting for the process failed.');
                }

                usleep(2000);

                continue;
            }

            $failedWaits = 0;

            if ($write !== []) {
                // A child that exits without reading its input must not raise a warning here.
                $bytes = @fwrite($stdin, substr($input, $written, self::CHUNK));
                $written += (int) $bytes;

                if ($bytes === false || $written >= strlen($input)) {
                    fclose($stdin);
                    $stdin = null;
                }
            }

            foreach ($read as $pipe) {
                $key   = array_search($pipe, $open, true);
                $chunk = (string) fread($pipe, self::CHUNK);

                if ($chunk === '' && feof($pipe)) {
                    unset($open[$key]);

                    continue;
                }

                if ($key === 2) {
                    $output[2] = substr($output[2] . $chunk, 0, self::MAX_ERROR_BYTES);

                    continue;
                }

                $output[1] .= $chunk;

                if (strlen($output[1]) > $maxOutputBytes) {
                    return new ProcessResult(-1, '', $output[2], outputExceeded: true);
                }
            }
        }

        // Both pipes are closed; the child may still need a moment to exit.
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) >= $deadline) {
                return new ProcessResult(-1, $output[1], $output[2], timedOut: true);
            }

            usleep(2000);
        }

        return new ProcessResult($status['exitcode'], $output[1], $output[2]);
    }
}
