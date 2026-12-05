<?php

declare(strict_types=1);

namespace Modules\Library\Support;

/**
 * Which files count as video.
 */
final class VideoFiles
{
    public const EXTENSIONS = [
        'avi', 'flv', 'm2ts', 'm4v', 'mkv', 'mov', 'mp4', 'mpeg', 'mpg', 'mts', 'ogm', 'ogv', 'ts', 'webm', 'wmv',
    ];

    public static function isVideo(string $name): bool
    {
        $dot = strrpos($name, '.');

        return $dot !== false && in_array(strtolower(substr($name, $dot + 1)), self::EXTENSIONS, true);
    }
}
