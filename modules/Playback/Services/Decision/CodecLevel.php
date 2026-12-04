<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/** Codec levels are compared in tenths: level 5.1 is 51. */
final class CodecLevel
{
    /** Converts the raw `level` value reported by FFprobe. */
    public static function fromProbe(string $codec, ?int $raw): ?int
    {
        if ($raw === null || $raw < 0) {
            return null;
        }

        return match (CodecName::codec($codec)) {
            // level_idc is thirty times the level.
            'hevc' => intdiv($raw, 3),
            // seq_level_idx: major = 2 + idx / 4, minor = idx % 4.
            'av1' => (2 + intdiv($raw, 4)) * 10 + $raw % 4,
            default => $raw,
        };
    }
}
