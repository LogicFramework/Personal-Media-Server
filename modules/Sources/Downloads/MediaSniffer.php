<?php

declare(strict_types=1);

namespace Modules\Sources\Downloads;

/**
 * Tells what a file is from its first bytes, never from a name or a header. The answer is
 * the extension the imported file gets; anything unrecognised is not imported.
 */
final class MediaSniffer
{
    /** @return string|null mp4, mkv, webm, avi, mpg or ts */
    public function extension(string $path): ?string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        $head = (string) fread($handle, 4096);
        fclose($handle);

        return match (true) {
            strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp'                                  => 'mp4',
            str_starts_with($head, "\x1A\x45\xDF\xA3") && str_contains(substr($head, 0, 64), 'webm') => 'webm',
            str_starts_with($head, "\x1A\x45\xDF\xA3")                                              => 'mkv',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'AVI '                        => 'avi',
            str_starts_with($head, "\x00\x00\x01\xBA") || str_starts_with($head, "\x00\x00\x01\xB3") => 'mpg',
            strlen($head) >= 189 && $head[0] === "\x47" && $head[188] === "\x47"                    => 'ts',
            default                                                                                  => null,
        };
    }
}
