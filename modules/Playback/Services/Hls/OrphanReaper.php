<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use RuntimeException;

/**
 * Finds and kills streaming FFmpeg processes that no supervisor owns any more.
 * It reads the process table, not the database: a process started just before a
 * crash may never have been recorded. Linux only, CLI only.
 *
 * Only call reap() while holding the supervisor lock.
 */
final class OrphanReaper
{
    private const SIGKILL    = 9;
    private const WAIT_STEPS = 100; // 100 x 50 ms

    public function __construct(private readonly string $cacheBase)
    {
    }

    /**
     * Processes writing a stream into this cache.
     *
     * @return list<int>
     */
    public function find(): array
    {
        $pids = [];

        foreach (glob('/proc/[0-9]*', GLOB_NOSORT) ?: [] as $directory) {
            // Empty when it has gone already or is a zombie: nothing to kill.
            $commandLine = (string) @file_get_contents($directory . '/cmdline');

            if ($this->isStreamWriter(explode("\0", rtrim($commandLine, "\0")))) {
                $pids[] = (int) basename($directory);
            }
        }

        sort($pids);

        return $pids;
    }

    /**
     * Matches the shape built by FfmpegCommand: something that merely reads the
     * cache must be left alone.
     *
     * @param list<string> $arguments
     */
    public function isStreamWriter(array $arguments): bool
    {
        $playlist = '#^' . preg_quote($this->cacheBase, '#') . '/[0-9a-f-]{36}/\d+/index\.m3u8$#D';

        return in_array('-hls_segment_filename', $arguments, true)
            && preg_match($playlist, (string) end($arguments)) === 1;
    }

    /**
     * Returns how many processes were killed.
     *
     * @throws RuntimeException when one is still there afterwards
     */
    public function reap(): int
    {
        $found = $this->find();

        if ($found === []) {
            return 0;
        }

        if (! function_exists('posix_kill')) {
            throw new RuntimeException('The posix extension is needed to stop orphaned stream processes.');
        }

        $left = $found;

        for ($step = 0; $step < self::WAIT_STEPS && $left !== []; $step++) {
            foreach ($left as $pid) {
                posix_kill($pid, self::SIGKILL);
            }

            usleep(50_000);
            $left = $this->find();
        }

        if ($left !== []) {
            throw new RuntimeException('Orphaned stream processes cannot be stopped: ' . implode(', ', $left));
        }

        return count($found);
    }
}
