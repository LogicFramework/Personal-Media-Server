<?php

declare(strict_types=1);

namespace Modules\Playback\Tests\Support;

/**
 * A minimal PGS (.sup) file: one white box on a transparent canvas of 320x180,
 * shown for 2 s. FFmpeg has no PGS encoder to generate one with.
 */
final class PgsFile
{
    private const CANVAS_WIDTH  = 320;
    private const CANVAS_HEIGHT = 180;
    private const X             = 100;
    private const Y             = 130;
    private const WIDTH         = 120;
    private const HEIGHT        = 30;

    public static function bytes(int $from = 2): string
    {
        $window  = pack('CCnnnn', 1, 0, self::X, self::Y, self::WIDTH, self::HEIGHT);
        $palette = pack('CC', 0, 0) . pack('CCCCC', 1, 235, 128, 128, 255);
        // One run of colour 1 per line, then the end of the line.
        $line   = pack('CCCC', 0, 0xC0 | (self::WIDTH >> 8), self::WIDTH & 0xFF, 1) . "\x00\x00";
        $pixels = str_repeat($line, self::HEIGHT);
        $object = pack('nCC', 0, 0, 0xC0) . substr(pack('N', strlen($pixels) + 4), 1) . pack('nn', self::WIDTH, self::HEIGHT) . $pixels;

        $shown = self::composition(0, 0x80, pack('nCCnn', 0, 0, 0, self::X, self::Y));
        $gone  = self::composition(1, 0x00);

        $to = $from + 2;

        return self::segment(0x16, $from, $shown) . self::segment(0x17, $from, $window) . self::segment(0x14, $from, $palette)
            . self::segment(0x15, $from, $object) . self::segment(0x80, $from, '')
            . self::segment(0x16, $to, $gone) . self::segment(0x17, $to, $window) . self::segment(0x80, $to, '');
    }

    private static function composition(int $number, int $state, string $object = ''): string
    {
        return pack('nnCnCCCC', self::CANVAS_WIDTH, self::CANVAS_HEIGHT, 0x10, $number, $state, 0, 0, $object === '' ? 0 : 1) . $object;
    }

    private static function segment(int $type, int $seconds, string $body): string
    {
        return 'PG' . pack('NNCn', $seconds * 90000, 0, $type, strlen($body)) . $body;
    }
}
