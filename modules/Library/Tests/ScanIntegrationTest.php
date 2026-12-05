<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use Modules\Library\Scan\ScanKind;
use Modules\Library\Scan\ScanStatus;
use Modules\Library\Tests\Support\LibraryTestCase;

/**
 * A scan with the real FFprobe and GuessIt on a tiny generated sample.
 *
 * @internal
 */
final class ScanIntegrationTest extends LibraryTestCase
{
    public function testScansAGeneratedMovie(): void
    {
        mkdir($this->root . '/movies');
        $result = service('processRunner', false)->run([
            'ffmpeg', '-v', 'error', '-nostdin', '-f', 'lavfi', '-i', 'testsrc=size=128x72:rate=25', '-t', '1',
            '-c:v', 'mpeg4', $this->root . '/movies/Quiet Harbour (2019).mkv',
        ]);
        $this->assertTrue($result->succeeded(), $result->stderr);
        file_put_contents($this->root . '/movies/broken (2000).mp4', 'not a video');
        file_put_contents($this->root . '/movies/Quiet Harbour (2019).ar.srt', "1\n00:00:00,000 --> 00:00:00,500\nx\n");
        $library = $this->library();

        $summary = service('libraryScanner', false)->scan($library->id, ScanKind::Incremental);

        $this->assertSame([ScanStatus::Completed, 2, 1], [$summary->status, $summary->added, $summary->errors]);
        $rows   = $this->rows();
        $movie  = $rows['Quiet Harbour (2019).mkv'];
        $parsed = json_decode($movie['parsed'], true);
        $this->assertSame(['present', 'Quiet Harbour', 2019], [$movie['status'], $parsed['title'], $parsed['year']]);
        $this->assertEqualsWithDelta(1000, (int) $movie['duration_ms'], 100);
        $this->assertSame('error', $rows['broken (2000).mp4']['status']);
        $this->assertSame('ar', $this->db->table('subtitles')->get()->getRowArray()['language']);
    }
}
