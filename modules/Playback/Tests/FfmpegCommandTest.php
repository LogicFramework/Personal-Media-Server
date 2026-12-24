<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\ImageSubtitle;
use Modules\Playback\Services\Hls\MediaInfo;
use Modules\Playback\Services\Hls\VideoEncoding;
use Modules\Playback\Services\Hls\VideoEncoder;
use PHPUnit\Framework\Attributes\DataProvider;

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

    public function testCopiedAacIsRewrappedForFragmentedMp4(): void
    {
        $command = $this->command('remux', new MediaInfo('h264', [1 => 2], [1]));

        $this->assertOption('-bsf:a', 'aac_adtstoasc', $command);
    }

    public function testTheAacFilterIsLeftOutForOtherAudio(): void
    {
        // FFmpeg refuses to start when the filter meets another codec.
        $info = new MediaInfo('h264', [1 => 2, 2 => 6], [1]);

        $this->assertNotContains('-bsf:a', $this->command('remux', $info, 2));
        $this->assertNotContains('-bsf:a', $this->command('audio_transcode', $info, 1));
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

    public function testVideoTranscodeEncodesH264AndAacInEqualSegments(): void
    {
        $command = $this->video(new VideoEncoding(VideoEncoder::Software, 1080), 7500);

        $this->assertOption('-c:v', 'libx264', $command);
        $this->assertOption('-c:a', 'aac', $command);
        $this->assertOption('-force_key_frames', 'expr:gte(t,n_forced*6)', $command);
        $this->assertOption('-maxrate', '8000k', $command);
        // Accurate seeking: the run begins at the position itself.
        $this->assertOption('-ss', '7.500', $command);
        $this->assertNotContains('-noaccurate_seek', $command);
        $this->assertNotContains('copy', $command);
        $this->assertOption('-map', '[video]', $command);
        $this->assertContains('0:1', $command);
        $this->assertSame(
            "[0:v:0]yadif=deint=interlaced,scale=w='min(iw,1920)':h='min(ih,1080)':force_original_aspect_ratio=decrease:force_divisible_by=2,format=yuv420p[video]",
            $this->option('-filter_complex', $command),
        );
    }

    /**
     * @param list<string> $expected options and their values
     * @param list<string> $absent
     */
    #[DataProvider('encoders')]
    public function testEachEncoderGetsItsArguments(VideoEncoder $encoder, int $height, array $expected, array $absent): void
    {
        $command = $this->video(new VideoEncoding($encoder, $height));
        $line    = implode(' ', $command);

        foreach ($expected as $part) {
            $this->assertStringContainsString($part, $line);
        }

        foreach ($absent as $part) {
            $this->assertStringNotContainsString($part, $line);
        }
    }

    /** @return iterable<string, array{VideoEncoder, int, list<string>, list<string>}> */
    public static function encoders(): iterable
    {
        yield 'software at 480' => [VideoEncoder::Software, 480, ['-c:v libx264', '-maxrate 2500k', 'min(iw,854)'], ['-hwaccel', 'vaapi', 'nvenc']];

        yield 'VAAPI' => [VideoEncoder::Vaapi, 720, ['-vaapi_device /dev/dri/renderD128', '-hwaccel vaapi', 'format=nv12,hwupload', '-c:v h264_vaapi', '-maxrate 4500k'], ['libx264']];

        yield 'NVENC' => [VideoEncoder::Nvenc, 1080, ['-hwaccel cuda', '-c:v h264_nvenc', '-forced-idr 1', 'format=yuv420p'], ['libx264', 'hwupload']];
    }

    public function testAPictureSubtitleIsDrawnBeforeScaling(): void
    {
        $inside = $this->video(new VideoEncoding(VideoEncoder::Software, 720, new ImageSubtitle(null, 3, width: 1920)), 5000);

        $this->assertStringContainsString('[0:3]scale=1920:-2[cues]', $this->option('-filter_complex', $inside));
        $this->assertNotContains('-itsoffset', $inside);

        $file = new ImageSubtitle('/media/main/a.sup', demuxer: 'sup', startMs: 2000, width: 1280);
        $command = $this->video(new VideoEncoding(VideoEncoder::Software, 720, $file), 5000);

        $this->assertStringContainsString('[1:s:0]scale=1280:-2[cues]', $this->option('-filter_complex', $command));
        $this->assertOption('-itsoffset', '-3.000', $command);
        $this->assertContains('file:/media/main/a.sup', $command);
        // The subtitle file is read from its start, with only the file protocol.
        $this->assertCount(1, array_keys($command, '-ss', true));
        $this->assertCount(2, array_keys($command, '-protocol_whitelist', true));
    }

    public function testVideoTranscodingNeedsToBeAskedFor(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->command('video_transcode', new MediaInfo('h264', []));
    }

    /** @return list<string> */
    private function video(VideoEncoding $video, int $offsetMs = 0): array
    {
        return (new FfmpegCommand('ffmpeg', 0, 0))->hls('/media/main/a.mkv', '/cache/x', 'video_transcode', new MediaInfo('mpeg4', [1 => 2]), 1, $offsetMs, video: $video);
    }

    /** @param list<string> $command */
    private function option(string $option, array $command): string
    {
        return $command[(int) array_search($option, $command, true) + 1];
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
