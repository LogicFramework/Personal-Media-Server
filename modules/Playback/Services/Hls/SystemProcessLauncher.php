<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use RuntimeException;
use Throwable;

/**
 * CLI only: PHP-FPM never runs external processes.
 *
 * Where util-linux setpriv works, the kernel kills each program as soon as this
 * process dies, even when it gets no chance to clean up.
 */
final class SystemProcessLauncher implements ProcessLauncher
{
    /** @var list<string>|null */
    private ?array $prefix = null;

    public function __construct(private readonly string $setprivPath = '')
    {
    }

    public function start(array $command, string $errorLog): ManagedProcess
    {
        // An array command is executed directly; no shell parses it. setpriv
        // replaces itself with the program, so the process id is the program's.
        $handle = proc_open([...$this->prefix(), ...$command], [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', $errorLog, 'w'],
        ], $pipes);

        if ($handle === false) {
            throw new RuntimeException('Could not start ' . basename($command[0]) . '.');
        }

        return new SystemProcess($handle);
    }

    /**
     * @return list<string>
     */
    private function prefix(): array
    {
        if ($this->prefix !== null) {
            return $this->prefix;
        }

        if ($this->setprivPath === '') {
            return $this->prefix = [];
        }

        $prefix = [$this->setprivPath, '--pdeathsig', 'KILL', '--'];

        try {
            $null   = ['file', '/dev/null', 'w'];
            $handle = @proc_open([...$prefix, 'true'], [1 => $null, 2 => $null], $pipes);
            $works  = $handle !== false && proc_close($handle) === 0;
        } catch (Throwable) {
            $works = false;
        }

        if (! $works) {
            log_message('warning', 'setpriv is not usable: FFmpeg would survive a killed supervisor until the next start.');
        }

        return $this->prefix = $works ? $prefix : [];
    }
}
