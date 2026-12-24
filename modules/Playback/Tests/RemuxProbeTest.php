<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\FfprobeInspector;
use Modules\Playback\Services\Hls\HlsCache;
use Modules\Playback\Services\Hls\RemuxProbe;
use Modules\Playback\Services\Hls\SystemProcessLauncher;
use Modules\Playback\Services\Grants\MediaPathResolver;

/**
 * Real FFmpeg and FFprobe: the trial run says whether a file can be prepared for streaming.
 *
 * @internal
 */
final class RemuxProbeTest extends CIUnitTestCase
{
    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir() . '/pms-probe-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/media', 0700, true);
        mkdir($this->base . '/cache', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));

        parent::tearDown();
    }

    public function testAFileFFmpegCanRemuxIsReportedReadyAndNothingIsLeftBehind(): void
    {
        $this->make('good.mkv', ['-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=50', '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000', '-t', '8', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-c:a', 'aac']);

        $report = $this->probe()->run($this->file('good.mkv'));

        $this->assertTrue($report->ok, $report->detail);
        $this->assertSame('ok', $report->reason);
        $this->assertSame('h264', $report->videoCodec);
        $this->assertCount(1, $report->audioChannels);
        $this->assertSame([], glob($this->base . '/cache/hls/*'), 'the scratch folder is removed');
        $this->assertFileExists($this->base . '/media/good.mkv');
    }

    /** FFmpeg writes a first segment as it gives up: that is not a playable start. */
    public function testAnFFmpegThatFailsAfterTheFirstSegmentIsReported(): void
    {
        $this->make('good.mkv', ['-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25', '-t', '2', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p']);
        $fake = $this->base . '/ffmpeg';
        file_put_contents($fake, <<<'SH'
            #!/bin/sh
            for last; do :; done
            out=$(dirname "$last")
            echo x > "$out/init.mp4"
            echo x > "$out/seg00000.m4s"
            echo x > "$out/index.m3u8"
            echo 'muxing failed' >&2
            exit 1
            SH);
        chmod($fake, 0700);
        $probe = new RemuxProbe(
            new FfprobeInspector('ffprobe'),
            new FfmpegCommand($fake, 0, 0),
            new SystemProcessLauncher(''),
            new HlsCache($this->base . '/cache'),
            200_000,
        );

        $report = $probe->run($this->file('good.mkv'), 'remux', 5);

        $this->assertFalse($report->ok);
        $this->assertSame('ended', $report->reason);
        $this->assertStringContainsString('muxing failed', $report->detail);
    }

    public function testAFileWithoutPictureIsSaidToHaveNone(): void
    {
        $this->make('sound.mka', ['-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000', '-t', '2', '-c:a', 'aac']);

        $report = $this->probe()->run($this->file('sound.mka'));

        $this->assertFalse($report->ok);
        $this->assertSame('no_video', $report->reason);
    }

    public function testAFileThatIsNotMediaIsUnreadable(): void
    {
        file_put_contents($this->base . '/media/text.mkv', 'not a video');

        $report = $this->probe()->run($this->file('text.mkv'));

        $this->assertFalse($report->ok);
        $this->assertSame('unreadable', $report->reason);
    }

    public function testAnFFmpegThatCannotStartIsReported(): void
    {
        $this->make('good.mkv', ['-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25', '-t', '2', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p']);
        $probe = new RemuxProbe(
            new FfprobeInspector('ffprobe'),
            new FfmpegCommand('/nonexistent/ffmpeg', 0, 0),
            new SystemProcessLauncher(''),
            new HlsCache($this->base . '/cache'),
            10_000,
        );

        $report = $probe->run($this->file('good.mkv'), 'remux', 5);

        $this->assertFalse($report->ok);
        $this->assertSame('cannot_start', $report->reason);
    }

    public function testOnlyAFileInsideARootIsLocated(): void
    {
        file_put_contents($this->base . '/media/a.mkv', 'x');
        file_put_contents($this->base . '/outside.mkv', 'x');
        $resolver = new MediaPathResolver('main:' . $this->base . '/media');

        $this->assertSame('a.mkv', $resolver->locate($this->base . '/media/a.mkv')?->relativePath);
        $this->assertNull($resolver->locate($this->base . '/outside.mkv'));
        $this->assertNull($resolver->locate($this->base . '/media/../outside.mkv'));
    }

    private function probe(): RemuxProbe
    {
        return new RemuxProbe(
            new FfprobeInspector('ffprobe'),
            new FfmpegCommand('ffmpeg', 0, 0),
            new SystemProcessLauncher('setpriv'),
            new HlsCache($this->base . '/cache'),
            20_000,
        );
    }

    private function file(string $name): \Modules\Playback\Services\Grants\MediaFile
    {
        $file = (new MediaPathResolver('main:' . $this->base . '/media'))->locate($this->base . '/media/' . $name);
        $this->assertNotNull($file);

        return $file;
    }

    /** @param list<string> $arguments */
    private function make(string $name, array $arguments): void
    {
        exec(implode(' ', array_map('escapeshellarg', ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin', ...$arguments, 'file:' . $this->base . '/media/' . $name])) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
    }
}
