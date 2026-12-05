<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use RuntimeException;

/**
 * Exactly one supervisor may own a cache directory. The kernel releases the lock
 * when the process ends, however it ends.
 */
final class SupervisorLock
{
    /** @var resource|null */
    private $handle;

    public function __construct(private readonly string $path)
    {
    }

    /** False when another supervisor holds the lock. */
    public function acquire(): bool
    {
        if ($this->handle !== null) {
            return true;
        }

        $directory = dirname($this->path);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the cache directory.');
        }

        // "e": close on exec. A surviving FFmpeg must not keep the lock.
        $handle = @fopen($this->path, 'ce');

        if ($handle === false) {
            throw new RuntimeException('Could not open the supervisor lock file.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
