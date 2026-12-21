<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Config\Database;
use Config\Pms;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\FfprobeInspector;
use Modules\Playback\Services\Hls\OrphanReaper;
use Modules\Playback\Services\Hls\StreamSupervisor;
use Modules\Playback\Services\Hls\SystemProcessLauncher;
use Modules\Playback\Services\Captions\ImageSubtitles;
use Modules\Playback\Services\Grants\MediaPathResolver;
use Modules\Playback\Services\Decision\TranscodeSettings;
use Modules\Playback\Services\Hls\VideoEncoder;
use Modules\Playback\Tests\Support\PgsFile;
use Modules\Playback\Tests\Support\SessionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Video conversion with real FFmpeg on generated media: the request through the
 * API, the supervisor, and what ends up in the segments. Software encoding only.
 *
 * @internal
 */
final class VideoTranscodePipelineTest extends SessionTestCase
{
    private StreamSupervisor $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        service('settings')->set(Pms::class . '.videoTranscodeEnabled', true);
        $this->supervisor = $this->supervisor(VideoEncoder::Software);
    }

    protected function tearDown(): void
    {
        $this->supervisor->shutdown();

        parent::tearDown();
    }

    public function testConvertsToH264AndAacWithAKeyframeAtEverySegment(): void
    {
        $file = $this->clip('a.mkv', 'testsrc2=size=640x360:rate=25', 20);
        $this->watchAs($this->ana);

        $session   = $this->started($file, ['capabilities' => ['max_height' => 240] + self::BROWSER]);
        $directory = $this->produce($session['id'], 1);

        $this->assertSame('video_transcode', $session['mode']);
        $this->assertSame(['h264', 'aac'], $this->codecs($directory));
        // Four segments of six seconds, each beginning with a keyframe.
        $this->assertEqualsWithDelta([6.0, 6.0, 6.0, 2.0], $this->segments($directory), 0.1);
        $this->assertEqualsWithDelta([0.0, 6.0, 12.0, 18.0], $this->keyframes($directory), 0.1);
        [$width, $height] = $this->pictureSize($directory);
        $this->assertLessThanOrEqual(240, $height);
        $this->assertEqualsWithDelta(16 / 9, $width / $height, 0.02);
    }

    public function testASmallPictureIsNotEnlarged(): void
    {
        $file = $this->clip('a.mkv', 'testsrc2=size=320x180:rate=25', 3);
        $this->watchAs($this->ana);

        $directory = $this->produce($this->started($file)['id'], 1);

        $this->assertSame([320, 180], $this->pictureSize($directory));
    }

    public function testARestartedRunBeginsAtTheRequestedFrame(): void
    {
        // Each frame has its number as brightness.
        $file = $this->clip('a.mkv', "color=c=black:size=320x180:rate=25,geq=lum='16+mod(N,200)':cb=128:cr=128", 20);
        $this->watchAs($this->ana);
        $session = $this->started($file);
        $this->produce($session['id'], 1);

        $this->api('POST', "api/v1/playback/{$session['id']}/seek", ['position_ms' => 7000])->assertStatus(200);
        $directory = $this->produce($session['id'], 2);

        $this->assertSame(7000, (int) Services::grants()->state($session['id'])['actual_offset_ms']);
        // 7 s is frame 175.
        $this->assertEqualsWithDelta(191, $this->brightness($directory, 0.0, 10, 10), 2);
        $this->assertEqualsWithDelta([6.0, 6.0, 1.0], $this->segments($directory), 0.1);
    }

    /** The cue is on screen from 2 s to 4 s of the file. */
    #[DataProvider('subtitleSources')]
    public function testAPictureSubtitleIsDrawnInBothTheFirstRunAndAfterASeek(bool $external): void
    {
        $this->media->file('root/ana/films/cue.sup', PgsFile::bytes());
        $file = $this->clip('a.mkv', 'color=c=black:size=320x180:rate=25', 10, $external ? null : 'cue.sup', ['stream_index' => 0, 'kind' => 'video', 'codec' => 'h264', 'profile' => 'High', 'level' => 40, 'width' => 320, 'height' => 180, 'bit_depth' => 8, 'is_default' => true]);
        $cue  = $this->subtitle($file, $external
            ? ['source' => 'external', 'relative_path' => 'cue.sup', 'format' => 'pgs', 'is_text' => false]
            : ['source' => 'embedded', 'stream_index' => 2, 'format' => 'hdmv_pgs_subtitle', 'is_text' => false]);
        $this->watchAs($this->ana);

        $session   = $this->started($file, ['subtitle_id' => $cue]);
        $directory = $this->produce($session['id'], 1);

        $this->assertSame('video_transcode', $session['mode']);
        $this->assertSame([false, true, true, false], array_map(
            fn (float $at): bool => $this->brightness($directory, $at, 160, 144) > 200,
            [1.0, 2.5, 3.5, 5.0],
        ));

        // The cue is already on screen where this run begins, and leaves on time.
        $this->api('POST', "api/v1/playback/{$session['id']}/seek", ['position_ms' => 3000])->assertStatus(200);
        $directory = $this->produce($session['id'], 2);

        $this->assertSame([true, false], array_map(
            fn (float $at): bool => $this->brightness($directory, $at, 160, 144) > 200,
            [0.5, 1.5],
        ));
    }

    /** @return iterable<string, array{bool}> */
    public static function subtitleSources(): iterable
    {
        yield 'track inside the video' => [false];

        yield 'SUP file beside it' => [true];
    }

    /** A subtitle file whose cue comes late must not hold the stream back until then. */
    public function testALateCueInASubtitleFileDoesNotDelayTheFirstSegment(): void
    {
        $this->media->file('root/ana/films/cue.sup', PgsFile::bytes(600));
        $file = $this->clip('a.mkv', 'testsrc2=size=320x180:rate=25', 120);
        $cue  = $this->subtitle($file, ['source' => 'external', 'relative_path' => 'cue.sup', 'format' => 'pgs', 'is_text' => false]);
        $this->watchAs($this->ana);

        $session  = $this->started($file, ['subtitle_id' => $cue]);
        $playlist = Services::hlsCache()->directory($session['id'], 1) . '/index.m3u8';
        $started  = microtime(true);

        do {
            $this->supervisor->tick();
            usleep(100_000);
            clearstatcache();
        } while (! is_file($playlist) && microtime(true) - $started < 60);

        // The whole film takes 27 s at the paced rate; one segment takes none of that.
        $this->assertLessThan(10.0, microtime(true) - $started);
    }

    /** No graphics card here: VAAPI fails and the stream is made in software. */
    public function testAMissingGraphicsCardFallsBackToSoftware(): void
    {
        if (file_exists('/dev/dri/renderD128')) {
            $this->markTestSkipped('This machine has a render device.');
        }

        $this->supervisor = $this->supervisor(VideoEncoder::Vaapi);
        $file             = $this->clip('a.mkv', 'testsrc2=size=320x180:rate=25', 3);
        $this->watchAs($this->ana);

        $directory = $this->produce($this->started($file)['id'], 1);

        $this->assertSame(['h264', 'aac'], $this->codecs($directory));
    }

    private function supervisor(VideoEncoder $encoder): StreamSupervisor
    {
        return new StreamSupervisor(
            Database::connect(),
            new MediaPathResolver('main:' . $this->root),
            new FfprobeInspector('ffprobe'),
            new SystemProcessLauncher('setpriv'),
            new FfmpegCommand('ffmpeg', 0, 0),
            Services::hlsCache(),
            2,
            90,
            1800,
            14400,
            PHP_INT_MAX,
            PHP_INT_MAX,
            3600,
            new OrphanReaper(Services::hlsCache()->basePath()),
            new ImageSubtitles(service('mediaDetails'), new MediaPathResolver('main:' . $this->root)),
            new TranscodeSettings(true, encoder: $encoder),
        );
    }

    /**
     * A generated file in Ana's library with its catalog rows. Its video is
     * MPEG-4, which the test browser cannot play, unless another row is given.
     *
     * @param array<string, mixed>|null $video
     */
    private function clip(string $name, string $source, int $seconds, ?string $subtitle = null, ?array $video = null): int
    {
        $folder = $this->root . '/ana/films/';
        $id     = $this->mediaFile($name, [$video ?? $this->video('mpeg4', 'Simple'), $this->audio(1)]);
        $this->db->table('media_files')->where('id', $id)->update(['duration_ms' => $seconds * 1000]);

        $this->capture([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin', '-y',
            '-f', 'lavfi', '-i', $source,
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
            // Without the offset FFmpeg would move the first cue to the start.
            ...($subtitle === null ? [] : ['-itsoffset', '2', '-f', 'sup', '-i', $folder . $subtitle]),
            '-map', '0:v', '-map', '1:a', ...($subtitle === null ? [] : ['-map', '2:s', '-c:s', 'copy']),
            '-t', (string) $seconds,
            ...($video === null ? ['-c:v', 'mpeg4', '-q:v', '2'] : ['-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p']),
            '-c:a', 'aac', 'file:' . $folder . $name,
        ]);

        return $id;
    }

    private function produce(string $id, int $generation): string
    {
        $deadline = microtime(true) + 60;

        do {
            $this->supervisor->tick();
            $state = Services::grants()->state($id);

            if ($state['status'] === 'complete') {
                return Services::hlsCache()->directory($id, $generation);
            }

            $this->assertNotSame('failed', $state['status'], (string) $state['error']);
            usleep(100_000);
        } while (microtime(true) < $deadline);

        $this->fail('The stream did not complete in time.');
    }

    /** @return list<float> */
    private function segments(string $directory): array
    {
        $playlist = (string) file_get_contents($directory . '/index.m3u8');
        $this->assertStringContainsString('#EXT-X-ENDLIST', $playlist);
        preg_match_all('/#EXTINF:([\d.]+)/', $playlist, $matches);

        return array_map(floatval(...), $matches[1]);
    }

    /** @return list<float> seconds from the first picture */
    private function keyframes(string $directory): array
    {
        $output = $this->capture(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'packet=pts_time,flags', '-of', 'csv=p=0', $directory . '/index.m3u8']);
        $times  = [];
        $keys   = [];

        foreach (array_filter(explode("\n", $output)) as $line) {
            [$time, $flags] = explode(',', $line);
            $times[]        = (float) $time;

            if (str_starts_with($flags, 'K')) {
                $keys[] = (float) $time;
            }
        }

        return array_map(static fn (float $time): float => $time - min($times), $keys);
    }

    /** @return list<string> */
    private function codecs(string $directory): array
    {
        $output = $this->capture(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name', '-of', 'csv=p=0', $directory . '/index.m3u8']);

        return array_values(array_unique(array_filter(explode("\n", $output))));
    }

    /** @return array{int, int} */
    private function pictureSize(string $directory): array
    {
        $output = $this->capture(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'csv=p=0', $directory . '/index.m3u8']);
        [$width, $height] = explode(',', trim(explode("\n", $output)[0]));

        return [(int) $width, (int) $height];
    }

    /** The luma of one pixel, this long after the run's first picture. */
    private function brightness(string $directory, float $seconds, int $x, int $y): int
    {
        $raw = $this->capture([
            'ffmpeg', '-v', 'error', '-nostdin', '-i', $directory . '/index.m3u8', '-map', '0:v:0',
            '-vf', sprintf('setpts=PTS-STARTPTS,select=gte(t\,%.3f),crop=2:2:%d:%d', max(0.0, $seconds - 0.001), $x, $y),
            '-frames:v', '1', '-pix_fmt', 'yuv420p', '-f', 'rawvideo', '-',
        ]);

        return ord($raw[0]);
    }

    /** @param list<string> $command */
    private function capture(array $command): string
    {
        $handle = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($handle), $errors);

        return $output;
    }
}
