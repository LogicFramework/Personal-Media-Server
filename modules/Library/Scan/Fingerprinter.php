<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

/**
 * Identifies a file's content cheaply: its size plus a hash of the first and
 * last blocks (LIB-07). The file is opened for reading only.
 */
final class Fingerprinter
{
    public const BLOCK_BYTES = 65536;

    /**
     * @return string|null null when the file is empty or cannot be read
     */
    public function fingerprint(string $path): ?string
    {
        $handle = is_file($path) && is_readable($path) ? @fopen($path, 'rb') : false;

        if ($handle === false) {
            return null;
        }

        try {
            $size = fstat($handle)['size'] ?? 0;

            // All empty files look alike.
            if ($size === 0) {
                return null;
            }

            $head = @stream_get_contents($handle, self::BLOCK_BYTES, 0);
            $tail = @stream_get_contents($handle, self::BLOCK_BYTES, max(0, $size - self::BLOCK_BYTES));

            if ($head === false || $tail === false || $head === '' || $tail === '') {
                return null;
            }

            return $size . ':' . hash('sha256', $head . $tail);
        } finally {
            fclose($handle);
        }
    }
}
