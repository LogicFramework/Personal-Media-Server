<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Config\App;
use Config\Pms;
use Modules\Playback\Tests\Support\SessionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Playback requests with video conversion switched on (PLY-03, PLY-07).
 *
 * @internal
 */
final class VideoTranscodeApiTest extends SessionTestCase
{
    public function testItIsOffUntilSomeoneSwitchesItOn(): void
    {
        $file  = $this->mediaFile('a.mp4', [$this->video('mpeg4', 'Simple'), $this->audio(1)]);
        $image = $this->picture($this->mediaFile('b.mp4'));
        $this->watchAs($this->ana);

        $this->assertFalse(config(Pms::class)->videoTranscodeEnabled);
        $this->assertProblem($this->play($file), 422, 'video_transcode_disabled');
        $this->assertProblem($this->play($image[0], ['subtitle_id' => $image[1]]), 422, 'image_subtitle_unsupported');
        $this->assertFalse($this->started($image[0])['subtitles'][0]['burn_in']);
    }

    public function testAnUnsupportedVideoIsConverted(): void
    {
        $this->switchOn();
        service('settings')->set(Pms::class . '.videoTranscodeMaxHeight', 720);
        $file = $this->mediaFile('a.mp4', [$this->video('mpeg4', 'Simple'), $this->audio(1)]);
        $this->watchAs($this->ana);

        $session = $this->started($file, ['start_ms' => 12_000]);

        $this->assertSame('video_transcode', $session['mode']);
        $this->assertSame(['video_codec_unsupported'], $session['reasons']);
        $this->assertStringEndsWith('/hls/index.m3u8', $session['url']);
        $row = $this->sessionRow($session['id']);
        $this->assertSame('video_transcode', $row['mode']);
        $this->assertSame(720, (int) $row['video_height']);

        $this->api('POST', "api/v1/playback/{$session['id']}/seek", ['position_ms' => 30_000])->assertStatus(200);
        $this->assertSame(30_000, (int) $this->sessionRow($session['id'])['start_offset_ms']);
    }

    public function testASecondConversionIsRefusedWhileOneRuns(): void
    {
        $this->switchOn();
        $converted = $this->mediaFile('a.mp4', [$this->video('mpeg4', 'Simple'), $this->audio(1)]);
        $remuxed   = $this->mediaFile('b.mkv');
        $this->watchAs($this->ana);
        $first = $this->started($converted);

        $this->assertProblem($this->play($converted), 422, 'transcode_limit_reached');
        // Copying video is not what is limited here.
        $this->started($remuxed);

        $this->api('DELETE', 'api/v1/playback/' . $first['id'])->assertStatus(204);
        $this->started($converted);
    }

    public function testAPictureSubtitleCanBeDrawnIntoTheVideo(): void
    {
        $this->switchOn();
        [$file, $image] = $this->picture($this->mediaFile('a.mp4'));
        $this->watchAs($this->ana);

        $plain = $this->started($file);
        $this->assertSame('direct', $plain['mode']);
        $this->assertSame([true, null, false], [$plain['subtitles'][0]['burn_in'], $plain['subtitles'][0]['url'], $plain['subtitles'][0]['selected']]);

        $burned = $this->started($file, ['subtitle_id' => $image]);
        $this->assertSame('video_transcode', $burned['mode']);
        $this->assertSame(['image_subtitle_unsupported'], $burned['reasons']);
        $this->assertTrue($burned['subtitles'][0]['selected']);
        $this->assertSame($image, (int) $this->sessionRow($burned['id'])['subtitle_id']);
    }

    /**
     * @param array<string, mixed> $video
     */
    #[DataProvider('neverConverted')]
    public function testWhatStaysUnplayable(array $video, string $code): void
    {
        $this->switchOn();
        [$file, $image] = $this->picture($this->mediaFile('a.mp4', [$video, $this->audio(1)]));
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file, ['subtitle_id' => $image]), 422, $code);
        $this->assertSame(0, $this->db->table('playback_sessions')->countAllResults());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function neverConverted(): iterable
    {
        $video = ['stream_index' => 0, 'kind' => 'video', 'codec' => 'hevc', 'profile' => 'Main 10', 'level' => 120, 'width' => 1920, 'height' => 1080, 'bit_depth' => 10, 'is_default' => true];

        yield 'HDR' => [$video + ['hdr_format' => 'hdr10'], 'hdr_unsupported'];

        yield '4K' => [['width' => 3840, 'height' => 2160] + $video, 'video_transcode_4k_unsupported'];
    }

    public function testAPictureFormatFfmpegCannotDrawIsRefused(): void
    {
        $this->switchOn();
        $file  = $this->mediaFile('a.mp4');
        $image = $this->subtitle($file, ['source' => 'embedded', 'stream_index' => 3, 'format' => 'xsub', 'is_text' => false]);
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file, ['subtitle_id' => $image]), 422, 'subtitle_unavailable');
        $this->assertFalse($this->started($file)['subtitles'][0]['burn_in']);
    }

    public function testACastDeviceGetsTheConvertedStreamToo(): void
    {
        $this->switchOn();
        service('settings')->set(Pms::class . '.castEnabled', true);
        config(App::class)->baseURL = 'https://pms.example.com/';
        $file = $this->mediaFile('a.mp4', [$this->video('mpeg4', 'Simple'), $this->audio(1)]);
        $this->watchAs($this->ana);

        $session = $this->started($file, ['target' => 'cast']);

        $this->assertSame('video_transcode', $session['mode']);
        $this->assertSame('cast', $this->sessionRow($session['id'])['target']);
    }

    private function switchOn(): void
    {
        service('settings')->set(Pms::class . '.videoTranscodeEnabled', true);
    }

    /** @return array{int, int} the file and its embedded picture subtitle */
    private function picture(int $file): array
    {
        return [$file, $this->subtitle($file, ['source' => 'embedded', 'stream_index' => 3, 'format' => 'hdmv_pgs_subtitle', 'is_text' => false])];
    }
}
