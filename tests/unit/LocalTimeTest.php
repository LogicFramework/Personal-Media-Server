<?php

declare(strict_types=1);

namespace Tests\unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Times are stored in UTC; the page marks them so the browser can show the viewer's own.
 *
 * @internal
 */
final class LocalTimeTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        helper('clock');
    }

    public function testATimestampAndStoredTextBecomeTheSameElement(): void
    {
        $expected = '<time datetime="2026-12-24T20:50:00Z" data-local="numeric" dir="ltr">2026-12-24 20:50 UTC</time>';

        $this->assertSame($expected, local_time(1798145400));
        $this->assertSame($expected, local_time('2026-12-24 20:50:00'));
        $this->assertSame($expected, local_time('2026-12-24T20:50:00Z'));
    }

    public function testTheStyleIsPassedToTheBrowser(): void
    {
        $this->assertStringContainsString('data-local="time"', local_time(1798145400, 'time'));
    }

    public function testATimeInsideATranslatedLineKeepsTheLineEscaped(): void
    {
        $line = lang_time('Admin.import.started', '2026-12-24 20:50:00');

        $this->assertStringContainsString(local_time('2026-12-24 20:50:00'), $line);
        $this->assertStringNotContainsString("\u{FFFC}", $line);
    }
}
