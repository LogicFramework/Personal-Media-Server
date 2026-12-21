<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Playback\Services\Captions\SubtitleMarkup;

/**
 * @internal
 */
final class SubtitleShiftTest extends CIUnitTestCase
{
    private const VTT = "WEBVTT\n\n00:01.000 --> 00:03.000\nover\n\n00:13.000 --> 00:15.000\nshowing\n\n"
        . "00:17.021 --> 00:19.021\n<i>two</i>\nlines\n\n01:00:14.035 --> 01:00:16.000 line:0\nlate\n";

    public function testCuesMoveOntoTheTimelineOfARun(): void
    {
        $this->assertSame(
            "WEBVTT\n\n00:00:00.000 --> 00:00:00.965\nshowing\n\n"
            . "00:00:02.986 --> 00:00:04.986\n<i>two</i>\nlines\n\n01:00:00.000 --> 01:00:01.965 line:0\nlate\n",
            SubtitleMarkup::shiftWebVtt(self::VTT, 14_035),
        );
    }

    public function testNoCueLeftStillGivesAValidDocument(): void
    {
        $this->assertSame("WEBVTT\n", SubtitleMarkup::shiftWebVtt(self::VTT, 7_200_000));
    }
}
