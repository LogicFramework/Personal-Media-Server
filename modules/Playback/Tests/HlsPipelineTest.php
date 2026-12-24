<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Config\Database;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\FfprobeInspector;
use Modules\Playback\Services\Hls\OrphanReaper;
use Modules\Playback\Services\Hls\StreamSupervisor;
use Modules\Playback\Services\Hls\SystemProcessLauncher;
use Modules\Playback\Services\Grants\IssuedGrant;
use Modules\Playback\Services\Grants\MediaPathResolver;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Real FFmpeg and FFprobe on a generated 20 s MKV: H.264 with a keyframe every
 * two seconds, AAC (stream 1) and DTS (stream 2).
 *
 * @internal
 */
final class HlsPipelineTest extends PlaybackTestCase
{
    private const FILE = "-clip it's #1 100%.mkv";

    private StreamSupervisor $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->run_([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin',
            '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
            '-map', '0:v', '-map', '1:a', '-map', '1:a', '-t', '20',
            '-c:v', 'libx264', '-preset', 'ultrafast', '-g', '50', '-keyint_min', '50', '-sc_threshold', '0', '-pix_fmt', 'yuv420p',
            '-c:a:0', 'aac', '-c:a:1', 'dca', '-ac:a:1', '2', '-strict', '-2',
            'file:' . $this->root . '/' . self::FILE,
        ]);

        // The clock is frozen by the base class; real processes run in real time.
        $this->supervisor = new StreamSupervisor(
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
        );
    }

    protected function tearDown(): void
    {
        $this->supervisor->shutdown();

        parent::tearDown();
    }

    public function testRemuxProducesACompletePlaylist(): void
    {
        $grant = Services::grants()->issue('main', self::FILE, mode: 'remux', audioStream: 1);

        $directory = $this->produce($grant, 1);

        $this->assertSame(['h264', 'aac'], $this->codecs($directory));
        $this->assertEqualsWithDelta(20.0, $this->playlistSeconds($directory), 0.5);
    }

    /** AAC in MPEG-TS has headers MP4 cannot hold, whatever the file is named. */
    public function testRemuxOfAnMpegTsNamedMkvProducesACompletePlaylist(): void
    {
        $this->run_([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin',
            '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
            '-t', '20', '-c:v', 'libx264', '-preset', 'ultrafast', '-g', '50', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-f', 'mpegts', 'file:' . $this->root . '/transport.mkv',
        ]);
        $grant = Services::grants()->issue('main', 'transport.mkv', mode: 'remux');

        $directory = $this->produce($grant, 1);

        $this->assertSame(['h264', 'aac'], $this->codecs($directory));
        $this->assertEqualsWithDelta(20.0, $this->playlistSeconds($directory), 0.5);
    }

    public function testDtsAudioIsConvertedToAacWhileVideoIsCopied(): void
    {
        $grant = Services::grants()->issue('main', self::FILE, mode: 'audio_transcode', audioStream: 2);

        $directory = $this->produce($grant, 1);

        $this->assertSame(['h264', 'aac'], $this->codecs($directory));
    }

    public function testSeekStartsAtThePrecedingKeyframe(): void
    {
        $grant = Services::grants()->issue('main', self::FILE, mode: 'audio_transcode', audioStream: 2);
        $this->produce($grant, 1);

        Services::grants()->seek($grant->id, 7500);
        $directory = $this->produce($grant, 2);

        $this->assertEqualsWithDelta(6000, (int) Services::grants()->state($grant->id)['actual_offset_ms'], 50);
        $this->assertEqualsWithDelta(14.0, $this->playlistSeconds($directory), 0.5);
    }

    /**
     * B-frames in Matroska make FFmpeg seek a little before the given time. The
     * recorded offset places subtitles, so the run must really begin there.
     */
    #[DataProvider('seekModes')]
    public function testSeekRunBeginsAtTheRecordedOffsetWithBFrames(string $mode, int $audio): void
    {
        $this->run_([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin',
            '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
            // Silence with a short tone at 9 s of the file.
            '-f', 'lavfi', '-i', 'aevalsrc=between(t\,9\,9.1)*sin(2*PI*1000*t):s=48000',
            '-map', '0:v', '-map', '1:a', '-map', '1:a', '-t', '20',
            '-c:v', 'libx264', '-preset', 'ultrafast', '-bf', '2', '-b_strategy', '0',
            '-g', '50', '-keyint_min', '50', '-sc_threshold', '0', '-pix_fmt', 'yuv420p',
            '-c:a:0', 'aac', '-c:a:1', 'dca', '-ac:a:1', '2', '-strict', '-2',
            'file:' . $this->root . '/bframes.mkv',
        ]);
        $grant = Services::grants()->issue('main', 'bframes.mkv', mode: $mode, audioStream: $audio);

        Services::grants()->seek($grant->id, 7500);
        $playlist = $this->produce($grant, 2) . '/index.m3u8';
        $offset   = (int) Services::grants()->state($grant->id)['actual_offset_ms'] / 1000;

        // The first picture of the run is the source picture at the offset.
        $this->assertSame(
            $this->pictureAt($this->root . '/bframes.mkv', $offset),
            $this->pictureAt($playlist, 0),
        );

        // The tone is heard as long after that picture as it is in the file.
        $keyframe = $offset + $this->startTime($this->root . '/bframes.mkv', 'format=start_time');
        $this->assertEqualsWithDelta(
            $this->toneAt($this->root . '/bframes.mkv') - $keyframe,
            $this->toneAt($playlist) - $this->startTime($playlist, 'stream=start_time'),
            0.05,
        );
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function seekModes(): array
    {
        return ['remux' => ['remux', 1], 'audio transcode' => ['audio_transcode', 2]];
    }

    private function pictureAt(string $file, float $seconds): string
    {
        $filter = $seconds > 0 ? sprintf("select=gte(t\,%.3f)", $seconds - 0.001) : 'null';
        $output = $this->run_(['ffmpeg', '-v', 'error', '-nostdin', '-i', $file, '-map', '0:v:0', '-vf', $filter, '-frames:v', '1', '-f', 'md5', '-']);

        return trim($output);
    }

    /** Timestamp at which the silence ends in the first audio stream. */
    private function toneAt(string $file): float
    {
        $handle = proc_open(
            ['ffmpeg', '-hide_banner', '-nostdin', '-copyts', '-i', 'file:' . $file, '-map', '0:a:0', '-af', 'silencedetect=n=-30dB:d=0.5', '-f', 'null', '-'],
            [2 => ['pipe', 'w']],
            $pipes,
        );
        $log = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($handle), $log);
        $this->assertSame(1, preg_match('/silence_end: ([\d.]+)/', $log, $found), 'No tone found.');

        return (float) $found[1];
    }

    private function startTime(string $file, string $entry): float
    {
        return (float) $this->run_(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', $entry, '-of', 'csv=p=0', 'file:' . $file]);
    }

    private function produce(IssuedGrant $grant, int $generation): string
    {
        $deadline = microtime(true) + 60;

        do {
            $this->supervisor->tick();
            $state = Services::grants()->state($grant->id);

            if ($state['status'] === 'complete') {
                return Services::hlsCache()->directory($grant->id, $generation);
            }

            $this->assertNotSame('failed', $state['status'], (string) $state['error']);
            usleep(100_000);
        } while (microtime(true) < $deadline);

        $this->fail('The stream did not complete in time.');
    }

    private function playlistSeconds(string $directory): float
    {
        $playlist = file_get_contents($directory . '/index.m3u8');
        $this->assertStringContainsString('#EXT-X-ENDLIST', $playlist);
        $this->assertStringContainsString('#EXT-X-MAP:URI="init.mp4"', $playlist);
        preg_match_all('/#EXTINF:([\d.]+)/', $playlist, $matches);

        return (float) array_sum($matches[1]);
    }

    /**
     * @return list<string>
     */
    private function codecs(string $directory): array
    {
        $output = $this->run_(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name', '-of', 'csv=p=0', $directory . '/index.m3u8']);

        return array_values(array_unique(array_filter(explode("\n", $output))));
    }

    /**
     * @param list<string> $command
     */
    private function run_(array $command): string
    {
        $handle = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($handle), $errors);

        return $output;
    }
}
