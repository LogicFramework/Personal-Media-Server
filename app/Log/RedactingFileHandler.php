<?php

declare(strict_types=1);

namespace App\Log;

use CodeIgniter\Log\Handlers\FileHandler;

/**
 * Playback tokens and signed picture addresses are bearer secrets. Request paths
 * end up in exception logs, so anything shaped like one is removed before it is
 * written.
 */
class RedactingFileHandler extends FileHandler
{
    public static function redact(string $message): string
    {
        return preg_replace('/pms[ga]_[A-Za-z0-9_-]+/', '[redacted]', $message) ?? '[unloggable message]';
    }

    public function handle($level, $message): bool
    {
        return parent::handle($level, self::redact($message));
    }
}
