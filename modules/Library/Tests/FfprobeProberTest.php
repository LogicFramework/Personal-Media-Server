<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Probe\FfprobeProber;
use Modules\Library\Probe\HdrFormat;
use Modules\Library\Probe\ProbeException;
use Modules\Library\Probe\StreamKind;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Tests\Support\FakeProcessRunner;
use Modules\Library\Tests\Support\TemporaryDirectory;

/**
 * Parsing of FFprobe output, with a faked process. See FfprobeIntegrationTest
 * for the real binary.
 *
 * @internal
 */
final class FfprobeProberTest extends CIUnitTestCase
{
    private TemporaryDirectory $media;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->media = new TemporaryDirectory();
        $this->file  = $this->media->file('Movie (2020).mkv', 'not really a movie');
    }

    protected function tearDown(): void
    {
        $this->media->remove();
        parent::tearDown();
    }

    public function testReturnsTypedStreams(): void
    {
        $info = $this->prober($this->json([
            [
                'index' => 0, 'codec_type' => 'video', 'codec_name' => 'hevc', 'profile' => 'Main 10', 'level' => 153,
                'width' => 3840, 'height' => 2160, 'pix_fmt' => 'yuv420p10le', 'avg_frame_rate' => '24000/1001',
                'color_transfer' => 'smpte2084', 'disposition' => ['default' => 1],
            ],
            [
                'index' => 1, 'codec_type' => 'audio', 'codec_name' => 'dts', 'profile' => 'DTS-HD MA', 'channels' => 6,
                'tags' => ['LANGUAGE' => 'ger', 'title' => 'Surround'], 'disposition' => ['default' => 1],
            ],
            [
                'index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip',
                'tags' => ['language' => 'eng'], 'disposition' => ['forced' => 1, 'hearing_impaired' => 1],
            ],
            ['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'tags' => ['language' => 'und']],
            ['index' => 4, 'codec_type' => 'video', 'codec_name' => 'mjpeg', 'disposition' => ['attached_pic' => 1]],
            ['index' => 5, 'codec_type' => 'attachment', 'codec_name' => 'ttf'],
        ]))->probe($this->file);

        $this->assertSame('matroska,webm', $info->container);
        $this->assertSame(5_400_040, $info->durationMs);
        $this->assertSame(8_000_000, $info->bitrate);
        $this->assertSame([0, 1, 2, 3], array_column($info->streams, 'index'));

        [$video, $audio, $text, $image] = $info->streams;

        $this->assertSame(StreamKind::Video, $video->kind);
        $this->assertSame(['hevc', 'Main 10', 153, 3840, 2160, 10], [
            $video->codec, $video->profile, $video->level, $video->width, $video->height, $video->bitDepth,
        ]);
        $this->assertSame(23.976, $video->frameRate);
        $this->assertSame(HdrFormat::Hdr10, $video->hdrFormat);

        $this->assertSame(['de', 6, 'Surround'], [$audio->language, $audio->channels, $audio->label]);
        $this->assertNull($audio->width);

        $this->assertSame('en', $text->language);
        $this->assertTrue($text->isTextSubtitle);
        $this->assertTrue($text->isForced);
        $this->assertTrue($text->isHearingImpaired);

        $this->assertFalse($image->isTextSubtitle);
        $this->assertNull($image->language);
    }

    public function testRecognizesDolbyVisionAndHlg(): void
    {
        $video = ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'hevc'];
        $info  = $this->prober($this->json([
            $video + ['color_transfer' => 'smpte2084', 'side_data_list' => [['side_data_type' => 'DOVI configuration record']]],
            ['index' => 1] + $video + ['color_transfer' => 'arib-std-b67', 'pix_fmt' => 'p010le'],
        ]))->probe($this->file);

        $this->assertSame(HdrFormat::DolbyVision, $info->streams[0]->hdrFormat);
        $this->assertSame(HdrFormat::Hlg, $info->streams[1]->hdrFormat);
        $this->assertSame(10, $info->streams[1]->bitDepth);
    }

    public function testRunsFfprobeWithAnArgumentListLimitedToLocalFiles(): void
    {
        $runner = FakeProcessRunner::returning(new ProcessResult(0, $this->json([
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
        ])));

        (new FfprobeProber($runner, '/usr/bin/ffprobe'))->probe($this->file);

        $command = $runner->calls[0]['command'];
        $this->assertSame('/usr/bin/ffprobe', $command[0]);
        $this->assertSame('file:' . $this->file, $command[array_key_last($command)]);
        $this->assertSame('file', $command[array_search('-protocol_whitelist', $command, true) + 1]);
    }

    /**
     * @dataProvider provideBadResults
     */
    public function testBadFileIsAProbeError(ProcessResult $result): void
    {
        $this->expectException(ProbeException::class);

        (new FfprobeProber(FakeProcessRunner::returning($result)))->probe($this->file);
    }

    /**
     * @return iterable<string, array{ProcessResult}>
     */
    public static function provideBadResults(): iterable
    {
        yield 'non-zero exit' => [new ProcessResult(1, '{}', 'moov atom not found')];

        yield 'timeout' => [new ProcessResult(-1, '', timedOut: true)];

        yield 'too much output' => [new ProcessResult(-1, '', outputExceeded: true)];

        yield 'crash' => [new ProcessResult(-1, '')];

        yield 'broken JSON' => [new ProcessResult(0, '{"streams": [')];

        yield 'empty object' => [new ProcessResult(0, '{}')];

        yield 'audio only' => [new ProcessResult(0, '{"format":{},"streams":[{"index":0,"codec_type":"audio"}]}')];
    }

    public function testErrorMessageDoesNotRevealTheFolder(): void
    {
        $result = new ProcessResult(1, '', 'file:' . $this->file . ': Invalid data found');

        try {
            (new FfprobeProber(FakeProcessRunner::returning($result)))->probe($this->file);
            $this->fail('Expected a ProbeException.');
        } catch (ProbeException $e) {
            $this->assertSame('FFprobe: Movie (2020).mkv: Invalid data found', $e->getMessage());
        }
    }

    public function testUnusableBinaryIsNotBlamedOnTheFile(): void
    {
        $this->expectException(ProcessException::class);

        (new FfprobeProber(FakeProcessRunner::returning(new ProcessResult(127, ''))))->probe($this->file);
    }

    /**
     * @dataProvider provideUnusablePaths
     */
    public function testUnusablePathNeverReachesFfprobe(string $path): void
    {
        $runner = FakeProcessRunner::returning(new ProcessResult(0, ''));

        try {
            (new FfprobeProber($runner))->probe($path);
            $this->fail('Expected a ProbeException.');
        } catch (ProbeException) {
            $this->assertSame([], $runner->calls);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnusablePaths(): iterable
    {
        yield 'relative' => ['movie.mkv'];

        yield 'URL' => ['https://example.com/movie.mkv'];

        yield 'missing' => ['/nonexistent/movie.mkv'];

        yield 'directory' => ['/tmp'];
    }

    /**
     * @param list<array<string, mixed>> $streams
     */
    private function json(array $streams): string
    {
        return json_encode([
            'streams' => $streams,
            'format'  => ['format_name' => 'matroska,webm', 'duration' => '5400.040000', 'bit_rate' => '8000000'],
        ], JSON_THROW_ON_ERROR);
    }

    private function prober(string $json): FfprobeProber
    {
        return new FfprobeProber(FakeProcessRunner::returning(new ProcessResult(0, $json)));
    }
}
