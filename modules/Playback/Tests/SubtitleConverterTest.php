<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use Modules\Library\Process\NativeProcessRunner;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Tests\Support\FakeProcessRunner;
use Modules\Playback\Services\Captions\SubtitleConverter;
use Modules\Playback\Services\Captions\SubtitleException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Runs the real FFmpeg on tiny generated samples.
 *
 * @internal
 */
final class SubtitleConverterTest extends CIUnitTestCase
{
    private const ASS = <<<'ASS'
        [Script Info]
        ScriptType: v4.00+

        [V4+ Styles]
        Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
        Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,2,2,10,10,10,1

        [Events]
        Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
        Dialogue: 0,0:00:05.00,0:00:06.00,Default,,0,0,0,,Second\NПривет\hмир
        Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\b1}Bold{\b0}, with commas & <tag> a-->b
        Dialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,{\p1}m 0 0 l 100 0 100 100{\p0}
        Dialogue: 0,0:00:07.00,0:00:08.00,Default,,0,0,0,,{\pos(10,10)}above\N\Nbelow
        Comment: 0,0:00:09.00,0:00:10.00,Default,,0,0,0,,hidden comment

        ASS;

    private const ASS_AS_VTT = <<<VTT
        WEBVTT

        00:01.000 --> 00:02.000
        <b>Bold</b>, with commas &amp; &lt;tag&gt; a--&gt;b

        00:05.000 --> 00:06.000
        Second
        Привет\u{00A0}мир

        00:07.000 --> 00:08.000
        above
        below

        VTT;

    private string $base;
    private string $media;
    private string $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base  = sys_get_temp_dir() . '/pms-sub-' . bin2hex(random_bytes(6));
        $this->media = $this->base . '/media';
        $this->cache = $this->base . '/cache';
        mkdir($this->media, 0700, true);
        mkdir($this->cache);
    }

    protected function tearDown(): void
    {
        $this->process(['rm', '-rf', '--', $this->base]);

        parent::tearDown();
    }

    public function testNonUtf8SrtBecomesUtf8WebVtt(): void
    {
        $source = $this->media . '/Film.ar.forced.srt';
        file_put_contents($source, iconv('UTF-8', 'CP1256', "1\r\n00:00:01,000 --> 00:00:02,500\r\n<i>مرحبا بالعالم</i>\r\n"));

        $result = $this->converter()->convertFile($source);

        $this->assertSame('CP1256', $result->encoding);
        $this->assertSame(1, $result->cues);
        $this->assertSame("WEBVTT\n\n00:01.000 --> 00:02.500\n<i>مرحبا بالعالم</i>\n", file_get_contents($result->path));
        $this->assertStringStartsWith($this->cache . '/subtitles/', $result->path);
    }

    public function testUtf16KeepsEveryCue(): void
    {
        $source = $this->media . '/a.srt';
        file_put_contents($source, "\xFF\xFE" . iconv('UTF-8', 'UTF-16LE', "1\n00:00:01,000 --> 00:00:02,000\nこんにちは\n\n2\n01:02:03,004 --> 01:02:04,000\n世界\n"));

        $result = $this->converter()->convertFile($source);

        $this->assertSame("WEBVTT\n\n00:01.000 --> 00:02.000\nこんにちは\n\n01:02:03.004 --> 01:02:04.000\n世界\n", file_get_contents($result->path));
    }

    public function testFirstCueKeepsItsTime(): void
    {
        $source = $this->media . '/late.srt';
        file_put_contents($source, "1\n00:10:00,000 --> 00:10:01,000\nlate\n");

        $this->assertStringContainsString('10:00.000 --> 10:01.000', (string) file_get_contents($this->converter()->convertFile($source)->path));
    }

    public function testMarkupIsEscapedAndStylingDropped(): void
    {
        $source = $this->media . '/a.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\n{\\an8}<font color=\"#ff0000\">Tom & Jerry</font> 1 < 2 --> &amp;\n");

        $this->assertSame(
            "WEBVTT\n\n00:01.000 --> 00:02.000\nTom &amp; Jerry 1 &lt; 2 --&gt; &amp;\n",
            file_get_contents($this->converter()->convertFile($source)->path),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function assProvider(): iterable
    {
        yield 'ass' => ['ass'];
        yield 'ssa extension' => ['ssa'];
    }

    #[DataProvider('assProvider')]
    public function testAssBecomesPlainWebVtt(string $extension): void
    {
        $source = $this->media . '/a.' . $extension;
        file_put_contents($source, self::ASS);

        $this->assertSame(self::ASS_AS_VTT, file_get_contents($this->converter()->convertFile($source)->path));
    }

    #[DataProvider('assProvider')]
    public function testAssIsAlsoKeptAsUtf8AssForStyledRendering(string $extension): void
    {
        $source = $this->media . '/a.ru.' . $extension;
        file_put_contents($source, iconv('UTF-8', 'CP1251', self::ASS));

        $result = $this->converter()->convertFile($source);
        $styled = SubtitleConverter::styledPath($result->path);

        $this->assertSame(substr($result->path, 0, -4) . '.ass', $styled);
        // The original script, styles and drawings included, only made UTF-8.
        $this->assertSame(self::ASS, file_get_contents($styled));
        $this->assertNoTemporaryFiles();
    }

    public function testOtherFormatsKeepNoAss(): void
    {
        $source = $this->media . '/a.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\none\n");

        $this->assertFileDoesNotExist(SubtitleConverter::styledPath($this->converter()->convertFile($source)->path));
    }

    public function testAnAssConvertedBeforeStyledCopiesIsConvertedAgain(): void
    {
        $source = $this->media . '/a.ass';
        file_put_contents($source, self::ASS);
        $first = $this->converter()->convertFile($source);
        unlink(SubtitleConverter::styledPath($first->path));

        $again = $this->converter()->convertFile($source);

        $this->assertFalse($again->cached);
        $this->assertFileExists(SubtitleConverter::styledPath($again->path));
        $this->assertTrue($this->converter()->convertFile($source)->cached);
    }

    public function testExternalVttIsNormalized(): void
    {
        $source = $this->media . '/a.vtt';
        file_put_contents($source, "WEBVTT\n\nSTYLE\n::cue { color: red }\n\nintro\n00:00:01.000 --> 00:00:02.000 line:0\nhello\n");

        $this->assertSame("WEBVTT\n\n00:01.000 --> 00:02.000\nhello\n", file_get_contents($this->converter()->convertFile($source)->path));
    }

    public function testResultIsCachedUntilTheSourceChanges(): void
    {
        $source = $this->media . '/a.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\none\n");
        $first  = $this->converter()->convertFile($source);
        $second = $this->converter()->convertFile($source);

        $this->assertFalse($first->cached);
        $this->assertTrue($second->cached);
        $this->assertSame($first->path, $second->path);

        touch($source, time() + 10);
        $this->assertNotSame($first->path, $this->converter()->convertFile($source)->path);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function containerProvider(): iterable
    {
        yield 'MKV SubRip' => ['mkv', 'srt'];
        yield 'MP4 timed text' => ['mp4', 'mov_text'];
        yield 'WebM WebVTT' => ['webm', 'webvtt'];
    }

    #[DataProvider('containerProvider')]
    public function testEmbeddedTextTrackIsExtracted(string $extension, string $codec): void
    {
        $video = $this->video($extension, $codec, "1\n00:00:01,000 --> 00:00:02,000\nمرحبا & Привет\n");

        $tracks = $this->converter()->tracks($video);
        $this->assertCount(1, $tracks);
        $this->assertTrue($tracks[0]->isText);
        $this->assertSame('ara', $tracks[0]->language);

        $result = $this->converter()->extractTrack($video, $tracks[0]->index);

        $this->assertSame("WEBVTT\n\n00:01.000 --> 00:02.000\nمرحبا &amp; Привет\n", file_get_contents($result->path));
        $this->assertTrue($this->converter()->extractTrack($video, $tracks[0]->index)->cached);
        $this->assertNoTemporaryFiles();
    }

    public function testEmbeddedAssTrackIsExtracted(): void
    {
        $video = $this->video('mkv', 'copy', self::ASS, 'ass');

        $result = $this->converter()->extractTrack($video, 1);

        $this->assertSame(self::ASS_AS_VTT, file_get_contents($result->path));
        // FFmpeg writes the script back from the track: same styles and events.
        $styled = (string) file_get_contents(SubtitleConverter::styledPath($result->path));
        $this->assertStringContainsString('Style: Default,Arial,20,', $styled);
        $this->assertStringContainsString('{\\p1}m 0 0 l 100 0 100 100{\\p0}', $styled);
        $this->assertStringContainsString('{\\pos(10,10)}above', $styled);
        $this->assertTrue($this->converter()->extractTrack($video, 1)->cached);

        // Converted before styled copies were kept: extracted again.
        unlink(SubtitleConverter::styledPath($result->path));
        $this->assertFalse($this->converter()->extractTrack($video, 1)->cached);
        $this->assertFileExists(SubtitleConverter::styledPath($result->path));
        $this->assertNoTemporaryFiles();
    }

    public function testStreamThatIsNotASubtitleIsRefused(): void
    {
        $video = $this->video('mkv', 'srt', "1\n00:00:01,000 --> 00:00:02,000\nx\n");

        $this->expectException(SubtitleException::class);
        $this->converter()->extractTrack($video, 0);
    }

    public function testSourcesAndMediaFolderAreNotTouched(): void
    {
        $video = $this->video('mkv', 'srt', "1\n00:00:01,000 --> 00:00:02,000\nx\n");
        file_put_contents($this->media . '/b.ru.srt', iconv('UTF-8', 'CP1251', "1\n00:00:01,000 --> 00:00:02,000\nПривет\n"));
        file_put_contents($this->media . '/c.ru.ass', iconv('UTF-8', 'CP1251', self::ASS));
        file_put_contents($this->media . '/empty.srt', '');
        $before = $this->snapshot();

        $this->converter()->extractTrack($video, 1);
        $this->converter()->convertFile($this->media . '/b.ru.srt');
        // The styled copy of an ASS file goes to the cache too, never beside the source.
        $this->assertStringStartsWith($this->cache . '/', SubtitleConverter::styledPath($this->converter()->convertFile($this->media . '/c.ru.ass')->path));

        try {
            $this->converter()->convertFile($this->media . '/empty.srt');
            $this->fail('An empty subtitle must be refused.');
        } catch (SubtitleException) {
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertNoTemporaryFiles();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeCacheProvider(): iterable
    {
        yield 'the media root' => ['media'];
        yield 'inside the media root' => ['media/cache'];
        yield 'around the media root' => ['around'];
        yield 'link into the media root' => ['link'];
        yield 'link below the cache' => ['linked-subfolder'];
        yield 'traversal' => ['cache/../media'];
        yield 'relative' => ['relative'];
    }

    #[DataProvider('unsafeCacheProvider')]
    public function testCacheThatReachesMediaIsRefused(string $case): void
    {
        $source = $this->media . '/a.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nx\n");

        $cache = match ($case) {
            'around'           => $this->base,
            'link'             => $this->base . '/link',
            'linked-subfolder' => $this->cache,
            'relative'         => 'writable/cache',
            default            => $this->base . '/' . $case,
        };

        if ($case === 'link') {
            symlink($this->media, $cache);
        } elseif ($case === 'linked-subfolder') {
            symlink($this->media, $this->cache . '/subtitles');
        }

        // "around" writes beside the media folder but is still a bad configuration.
        $root   = $case === 'around' ? $this->base . '/subtitles' : $this->media;
        $before = $this->snapshot();

        try {
            (new SubtitleConverter(new NativeProcessRunner(), $cache, [$root]))->convertFile($source);
            $this->fail('The cache must be refused.');
        } catch (SubtitleException) {
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function testMediaRootsMustBeConfigured(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SubtitleConverter(new NativeProcessRunner(), $this->cache, []);
    }

    public function testHostileFileNamesAreOnlyNames(): void
    {
        $source = $this->media . '/-i http:x; $(touch pwned) `id` | "q".srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nx\n");

        $this->assertSame(1, $this->converter()->convertFile($source)->cues);
        $this->assertFileDoesNotExist('pwned');
    }

    public function testPlaylistDisguisedAsASubtitleReadsNothingElse(): void
    {
        file_put_contents($this->base . '/secret.srt', "1\n00:00:01,000 --> 00:00:02,000\nsecret\n");
        $source = $this->media . '/a.srt';
        file_put_contents($source, "ffconcat version 1.0\nfile '{$this->base}/secret.srt'\n");

        $this->expectException(SubtitleException::class);
        $this->converter()->convertFile($source);
    }

    // That a runaway program is killed, and that nothing runs outside the CLI, is NativeProcessRunnerTest's.
    public function testARunawayProgramFailsTheConversion(): void
    {
        $source = $this->media . '/movie.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $runner    = FakeProcessRunner::returning(new ProcessResult(-1, '', '', timedOut: true));
        $converter = new SubtitleConverter($runner, $this->cache, [$this->media]);

        $this->expectException(SubtitleException::class);
        $this->expectExceptionMessage('exceeded the limit');

        $converter->convertFile($source);
    }

    private function converter(): SubtitleConverter
    {
        return new SubtitleConverter(new NativeProcessRunner(), $this->cache, [$this->media]);
    }

    /** Two seconds of video with one subtitle stream. */
    private function video(string $extension, string $codec, string $subtitle, string $format = 'srt'): string
    {
        $input = $this->base . '/input.' . $format;
        file_put_contents($input, $subtitle);
        $video = $this->media . '/video.' . $extension;

        $this->process([
            'ffmpeg', '-nostdin', '-v', 'error',
            '-f', 'lavfi', '-i', 'color=s=64x64:d=10:r=5',
            '-i', $input,
            '-map', '0:v', '-map', '1:s',
            '-c:v', $extension === 'webm' ? 'libvpx' : 'mpeg4',
            '-c:s', $codec,
            '-metadata:s:s:0', 'language=ara',
            $video,
        ]);

        return $video;
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function process(array $command): void
    {
        $result = (new NativeProcessRunner())->run($command, timeoutSeconds: 60);
        $this->assertSame(0, $result->exitCode, $result->stderr);
    }

    /**
     * @return array<string, array{int, string}>
     */
    private function snapshot(): array
    {
        clearstatcache();
        $files = ['.' => [(int) filemtime($this->media), '']];

        foreach (array_diff((array) scandir($this->media), ['.', '..']) as $name) {
            $path         = $this->media . '/' . $name;
            $files[$name] = [(int) filemtime($path), is_file($path) ? (string) md5_file($path) : ''];
        }

        return $files;
    }

    private function assertNoTemporaryFiles(): void
    {
        $this->assertSame([], glob($this->cache . '/subtitles/*/*.tmp.*'));
    }
}
