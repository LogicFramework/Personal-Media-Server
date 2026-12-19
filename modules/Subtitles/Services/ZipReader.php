<?php

declare(strict_types=1);

namespace Modules\Subtitles\Services;

use Closure;
use Modules\Subtitles\Providers\ProviderFile;
use Modules\Subtitles\Providers\SubtitleProviderException;

/**
 * Reads one subtitle file out of a ZIP archive from the internet, in memory.
 * Nothing is written, no entry name is used as a path, and the declared sizes
 * are checked while inflating, so a small archive cannot grow into a large file.
 * Encrypted, ZIP64 and multi-disk archives are refused.
 */
final class ZipReader
{
    /**
     * @param list<string>      $extensions wanted extensions, best first
     * @param Closure(string):bool|null $accept whether an entry (its file name) may be used, asked only of archives of several files
     *
     * @throws SubtitleProviderException NO_FILE when nothing usable is inside, INVALID for a broken archive
     */
    public function firstSubtitle(string $zip, array $extensions, int $maxEntries, int $maxBytes, ?Closure $accept = null): ProviderFile
    {
        $best     = null;
        $eligible = [];

        foreach ($this->entries($zip, $maxEntries) as $entry) {
            $rank = array_search(strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION)), $extensions, true);

            if ($rank !== false && $entry['size'] !== 0) {
                $eligible[] = [$rank, $entry];
            }
        }

        // An archive of several files (a season) is narrowed to the entries $accept wants by name;
        // an archive of one file is taken as it is.
        if ($accept !== null && count($eligible) > 1) {
            $eligible = array_values(array_filter($eligible, static fn (array $item): bool => $accept(basename(str_replace('\\', '/', $item[1]['name'])))));
        }

        foreach ($eligible as $item) {
            if ($best === null || $item[0] < $best[0]) {
                $best = $item;
            }
        }

        if ($best === null) {
            throw new SubtitleProviderException(SubtitleProviderException::NO_FILE, 'The archive holds no supported subtitle file.');
        }

        $entry = $best[1];

        if ($entry['size'] > $maxBytes) {
            throw new SubtitleProviderException(SubtitleProviderException::INVALID, 'The subtitle file in the archive is too large.');
        }

        return new ProviderFile($this->displayName($entry['name']), $this->inflate($zip, $entry));
    }

    /**
     * @return list<array{name: string, method: int, packed: int, size: int, crc: int, offset: int}>
     */
    private function entries(string $zip, int $maxEntries): array
    {
        // The end record is in the last 64 KiB, after an optional comment.
        $from = max(0, strlen($zip) - 65_557);
        $end  = strrpos(substr($zip, $from), "PK\x05\x06");
        $end  = $end === false ? false : $end + $from;

        if ($end === false || strlen($zip) < $end + 22) {
            throw $this->broken();
        }

        $head = unpack('vdisk/vcdDisk/vonDisk/vcount/Vsize/Voffset', substr($zip, $end + 4, 18));

        if ($head === false || $head['disk'] !== 0 || $head['cdDisk'] !== 0 || $head['count'] === 0xFFFF || $head['offset'] === 0xFFFFFFFF) {
            throw $this->broken();
        }

        if ($head['count'] > $maxEntries) {
            throw new SubtitleProviderException(SubtitleProviderException::INVALID, 'The archive holds too many files.');
        }

        $entries = [];
        $at      = $head['offset'];

        for ($i = 0; $i < $head['count']; $i++) {
            if (substr($zip, $at, 4) !== "PK\x01\x02" || strlen($zip) < $at + 46) {
                throw $this->broken();
            }

            $f = unpack('vflags/vmethod/x4/Vcrc/Vpacked/Vsize/vnameLength/vextraLength/vcommentLength/x8/Voffset', substr($zip, $at + 8, 38));

            if ($f === false) {
                throw $this->broken();
            }

            $name = substr($zip, $at + 46, $f['nameLength']);

            if (strlen($name) !== $f['nameLength']) {
                throw $this->broken();
            }

            // Bit 0: encrypted. Directories end in a slash and hold no data.
            if (($f['flags'] & 1) === 0 && ! str_ends_with($name, '/')) {
                $entries[] = ['name' => $name, 'method' => $f['method'], 'packed' => $f['packed'], 'size' => $f['size'], 'crc' => $f['crc'], 'offset' => $f['offset']];
            }

            $at += 46 + $f['nameLength'] + $f['extraLength'] + $f['commentLength'];
        }

        return $entries;
    }

    /**
     * @param array{name: string, method: int, packed: int, size: int, crc: int, offset: int} $entry
     */
    private function inflate(string $zip, array $entry): string
    {
        $at = $entry['offset'];

        if (substr($zip, $at, 4) !== "PK\x03\x04") {
            throw $this->broken();
        }

        $local = unpack('vnameLength/vextraLength', substr($zip, $at + 26, 4));

        if ($local === false) {
            throw $this->broken();
        }

        $data = substr($zip, $at + 30 + $local['nameLength'] + $local['extraLength'], $entry['packed']);

        if (strlen($data) !== $entry['packed']) {
            throw $this->broken();
        }

        $content = match ($entry['method']) {
            0       => $data,
            8       => @gzinflate($data, $entry['size'] + 1),
            default => false,
        };

        if (! is_string($content) || strlen($content) !== $entry['size'] || crc32($content) !== $entry['crc']) {
            throw $this->broken();
        }

        return $content;
    }

    /** Only the file name, never a path, and only printable characters. */
    private function displayName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));

        return mb_substr(preg_replace('/[^\p{L}\p{N} ._()\[\]-]+/u', '_', mb_scrub($base, 'UTF-8')) ?? '', 0, 120, 'UTF-8');
    }

    private function broken(): SubtitleProviderException
    {
        return new SubtitleProviderException(SubtitleProviderException::INVALID, 'The archive is damaged or of an unsupported kind.');
    }
}
