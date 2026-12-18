<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use Config\Pms;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Services\FileChecks;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Tests\Support\FakeProcessRunner;

/**
 * Files are decoded in a few places by the worker, and what goes wrong is recorded. FFmpeg only
 * reads: its output goes nowhere.
 *
 * @internal
 */
final class FileChecksTest extends ActivityTestCase
{
    private FakeProcessRunner $ffmpeg;

    private function checks(): FileChecks
    {
        // A file named "damaged" answers with many decoder errors.
        $this->ffmpeg = new FakeProcessRunner(static fn (array $command): ProcessResult => str_contains($command[array_search('-i', $command, true) + 1], 'damaged')
            ? new ProcessResult(0, '', str_repeat("[h264] error while decoding MB 1 2\n", 6))
            : new ProcessResult(0, ''));

        return new FileChecks($this->db, $this->ffmpeg, new MediaRoots(config(Pms::class)->mediaRoots), 'ffmpeg');
    }

    public function testFilesAreDecodedInThreePlacesAndProblemsAreRecorded(): void
    {
        $good    = $this->mediaFile('good.mp4');
        $damaged = $this->mediaFile('damaged.mp4');
        $silent  = $this->mediaFile('silent.mp4', [$this->video()]);
        $checks  = $this->checks();

        $this->assertSame(3, $checks->runBatch());
        $this->assertSame(['present' => 3, 'checked' => 3, 'problems' => 2], $checks->counts());

        $found = [];

        foreach ($checks->problems() as $problem) {
            $found[$problem['id']] = $problem['problems'];
        }

        $this->assertSame([$damaged => ['decode_errors'], $silent => ['no_audio']], $found);

        // The good file: start, middle and end, sent nowhere.
        $calls = array_values(array_filter($this->ffmpeg->calls, static fn (array $c): bool => str_ends_with($c['command'][array_search('-i', $c['command'], true) + 1], '/good.mp4')));
        $this->assertSame(['0', '300', '584'], array_map(static fn (array $c): string => $c['command'][array_search('-ss', $c['command'], true) + 1], $calls));
        $this->assertSame(['-f', 'null', '-'], array_slice($calls[0]['command'], -3));

        // Nothing is checked again until a file changes.
        $this->assertSame(0, $checks->runBatch());
        $this->db->table('media_files')->where('id', $good)->update(['size_bytes' => 200]);
        $this->assertSame(1, $checks->runBatch());
    }

    public function testAFileThatCannotBeFoundIsReportedWithoutRunningAnything(): void
    {
        $gone   = $this->mediaFile('gone.mp4', write: false);
        $checks = $this->checks();

        $this->assertSame(['unreachable'], $checks->check($checks->due(1)[0]));
        $this->assertSame([], $this->ffmpeg->calls);
        $this->assertSame($gone, $checks->problems()[0]['id']);
    }

    public function testTheLibraryReportListsThem(): void
    {
        $this->mediaFile('damaged.mp4');
        $this->checks()->runBatch();

        $this->watchAs($this->admin);
        $page = (string) $this->visit('/admin/report')->response()->getBody();
        $this->assertStringContainsString(esc(lang('Admin.report.problems.decode_errors')), $page);
        $this->assertStringContainsString('damaged.mp4', $page);
    }
}
