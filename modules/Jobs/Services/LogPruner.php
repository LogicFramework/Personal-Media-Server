<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

/**
 * Deletes old application log files. The framework starts one a day (log-YYYY-MM-DD.log) and
 * never removes any; nothing else in the folder is touched.
 */
final class LogPruner
{
    public function __construct(
        private readonly string $directory,
        private readonly int $keepDays,
    ) {
    }

    /**
     * The age is read from the name, which a copy or restore does not change.
     *
     * @return int number of files deleted
     */
    public function prune(?int $now = null): int
    {
        if ($this->keepDays < 1) {
            return 0;
        }

        $oldest  = date('Y-m-d', ($now ?? time()) - $this->keepDays * 86400);
        $deleted = 0;

        foreach (glob(rtrim($this->directory, '/\\') . '/log-*.log') ?: [] as $file) {
            if (preg_match('/^log-(\d{4}-\d{2}-\d{2})\.log$/D', basename($file), $match) !== 1 || $match[1] >= $oldest) {
                continue;
            }

            if (is_file($file) && @unlink($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
