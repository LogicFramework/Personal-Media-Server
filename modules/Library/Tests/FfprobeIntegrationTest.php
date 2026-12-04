<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Probe\ProbeException;
use Modules\Library\Probe\StreamKind;
use Modules\Library\Tests\Support\TemporaryDirectory;

/**
 * The real FFprobe on tiny samples generated for the test.
 *
 * @internal
 */
final class FfprobeIntegrationTest extends CIUnitTestCase
{
    private TemporaryDirectory $media;

    protected function setUp(): void
    {
        parent::setUp();
        $this->media = new TemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->media->remove();
        parent::tearDown();
    }

    public function testProbesAGeneratedFileWithoutTouchingIt(): void
    {
        $subtitles = $this->media->file('cues.srt', "1\n00:00:00,000 --> 00:00:00,500\nHello\n");
        // A name that would be dangerous in a shell.
        $path = $this->media->path . "/-It's a \$(test) & more.mkv";

        $this->generate([
            '-f', 'lavfi', '-i', 'testsrc=size=128x72:rate=25', '-f', 'lavfi', '-i', 'sine=frequency=440',
            '-i', $subtitles, '-t', '1', '-map', '0:v', '-map', '1:a', '-map', '2:s',
            '-c:v', 'mpeg4', '-c:a', 'aac', '-c:s', 'srt',
            '-metadata:s:a:0', 'language=fre', '-metadata:s:s:0', 'language=eng', '-disposition:s:0', 'forced',
            $path,
        ]);

        $before = $this->media->snapshot();
        $info   = service('mediaProber', false)->probe($path);

        $this->assertSame($before, $this->media->snapshot());
        $this->assertStringContainsString('matroska', $info->container);
        $this->assertEqualsWithDelta(1000, $info->durationMs, 100);

        [$video] = $info->streamsOfKind(StreamKind::Video);
        [$audio] = $info->streamsOfKind(StreamKind::Audio);
        [$text]  = $info->streamsOfKind(StreamKind::Subtitle);

        $this->assertSame(['mpeg4', 128, 72, 8, 25.0], [$video->codec, $video->width, $video->height, $video->bitDepth, $video->frameRate]);
        $this->assertSame(['aac', 'fr', 1], [$audio->codec, $audio->language, $audio->channels]);
        $this->assertSame(['subrip', 'en', true, true], [$text->codec, $text->language, $text->isForced, $text->isTextSubtitle]);
    }

    /**
     * @dataProvider provideCorruptContent
     */
    public function testCorruptFileIsReportedAsAnError(string $content): void
    {
        $this->expectException(ProbeException::class);

        service('mediaProber', false)->probe($this->media->file('broken.mp4', $content));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCorruptContent(): iterable
    {
        yield 'empty' => [''];

        yield 'garbage' => [str_repeat("\x13\x37garbage", 5000)];

        yield 'truncated header' => ["\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41"];

        yield 'playlist pointing at the network' => ["#EXTM3U\n#EXT-X-TARGETDURATION:6\n#EXTINF:6,\nhttp://127.0.0.1:1/a.ts\n#EXT-X-ENDLIST\n"];
    }

    /**
     * @param list<string> $arguments
     */
    private function generate(array $arguments): void
    {
        $result = service('processRunner', false)->run(['ffmpeg', '-v', 'error', '-nostdin', ...$arguments]);

        $this->assertTrue($result->succeeded(), $result->stderr);
    }
}
