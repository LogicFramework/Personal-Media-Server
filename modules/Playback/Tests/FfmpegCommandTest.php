<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\MediaInfo;

/**
 * @internal
 */
final class FfmpegCommandTest extends CIUnitTestCase
{
    public function testRemuxCopiesBothStreams(): void
    {
        $command = $this->command('remux', new MediaInfo('h264', [1 => 2]));

        $this->assertOption('-c:v', 'copy', $command);
        $this->assertOption('-c:a', 'copy', $command);
        $this->assertContains('0:1', $command);
        $this->assertNotContains('-ss', $command);
        $this->assertNotContains('hvc1', $command);
    }

    public function testAudioTranscodeNeverTouchesVideoAndCapsChannels(): void
    {
        $command = $this->command('audio_transcode', new MediaInfo('hevc', [1 => 2, 2 => 8]), 2);

        $this->assertOption('-c:v', 'copy', $command);
        $this->assertOption('-c:a', 'aac', $command);
        $this->assertOption('-b:a', '384k', $command);
        $this->assertOption('-tag:v', 'hvc1', $command);
        $this->assertContains('0:2', $command);
    }

    public function testFileNamesCannotBecomeOptionsOrProtocols(): void
    {
        $name    = '/media/main/-y http: $(reboot).mkv';
        $command = (new FfmpegCommand('ffmpeg', 8, 60))->hls($name, '/cache/x', 'remux', new MediaInfo('h264', []), null, 0);

        $this->assertOption('-i', 'file:' . $name, $command);
        $this->assertOption('-protocol_whitelist', 'file', $command);
        $this->assertLessThan(array_search('-i', $command, true), array_search('-protocol_whitelist', $command, true));
    }

    public function testOffsetAndReadRate(): void
    {
        $command = (new FfmpegCommand('ffmpeg', 8, 60))->hls('/m/a.mkv', '/c', 'remux', new MediaInfo('h264', []), null, 6000);

        $this->assertOption('-ss', '6.140', $command);
        $this->assertContains('-noaccurate_seek', $command);
        $this->assertOption('-readrate', '8', $command);
        $this->assertOption('-readrate_initial_burst', '60', $command);
    }

    public function testVideoTranscodingIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->command('video_transcode', new MediaInfo('h264', []));
    }

    /**
     * @return list<string>
     */
    private function command(string $mode, MediaInfo $info, ?int $audio = null): array
    {
        return (new FfmpegCommand('ffmpeg', 0, 0))->hls('/media/main/a.mkv', '/cache/x', $mode, $info, $audio, 0);
    }

    /**
     * @param list<string> $command
     */
    private function assertOption(string $option, string $value, array $command): void
    {
        $at = array_search($option, $command, true);

        $this->assertNotFalse($at, "missing {$option}");
        $this->assertSame($value, $command[$at + 1]);
    }
}
