<?php

declare(strict_types=1);

namespace App\Log;

use CodeIgniter\Log\Handlers\FileHandler;

/**
 * Playback tokens are bearer secrets. Request paths end up in exception logs,
 * so anything shaped like a token is removed before it is written.
 */
class RedactingFileHandler extends FileHandler
{
    public static function redact(string $message): string
    {
        return preg_replace('/pmsg_[A-Za-z0-9_-]+/', '[redacted]', $message) ?? '[unloggable message]';
    }

    public function handle($level, $message): bool
    {
        return parent::handle($level, self::redact($message));
    }
}
