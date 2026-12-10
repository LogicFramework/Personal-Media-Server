<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Playback\Jobs\ConvertSubtitleJob;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * WebVTT through the grant: PHP only queues, the worker's job converts with the
 * real FFmpeg, Nginx delivers.
 *
 * @internal
 */
final class SubtitleDeliveryTest extends SessionTestCase
{
    private const SRT = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";

    public function testChoosingASubtitleQueuesItsConversionAndThenServesIt(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->media->file('root/ana/films/a.en.srt', self::SRT);
        $subtitle = $this->subtitle($file, ['relative_path' => 'a.en.srt']);
        $this->watchAs($this->ana);

        $url = $this->started($file, ['subtitle_id' => $subtitle])['subtitles'][0]['url'];

        $this->assertSame('pending', $this->row($subtitle)['cache_status']);
        $waiting = $this->fetch($url);
        $waiting->assertStatus(503);
        $waiting->assertHeader('Retry-After', '1');
        // Repeated requests do not pile up jobs.
        $this->assertSame(1, $this->db->table('jobs')->where('type', 'convert_subtitle')->countAllResults());

        $this->work();

        $row = $this->row($subtitle);
        $this->assertSame('ready', $row['cache_status']);
        $served = $this->assertServed($url);
        $served->assertHeader('X-Accel-Redirect', '/_cache/' . $row['cache_name']);
        $served->assertHeader('Content-Type', 'text/vtt; charset=utf-8');
        $served->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertStringContainsString('Hello', (string) file_get_contents($this->cache . '/' . $row['cache_name']));
        // The source is untouched.
        $this->assertSame(self::SRT, file_get_contents($this->root . '/ana/films/a.en.srt'));

        // The cache is disposable.
        unlink($this->cache . '/' . $row['cache_name']);
        $this->fetch($url)->assertStatus(503);
        $this->work();
        $this->assertServed($url);
    }

    public function testAnEmbeddedTextSubtitleIsExtracted(): void
    {
        $file = $this->mediaFile('a.mkv', write: false);
        $this->media->file('input.srt', self::SRT);
        exec(implode(' ', array_map(escapeshellarg(...), [
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin',
            '-f', 'lavfi', '-i', 'testsrc2=size=64x64:rate=5', '-i', $this->media->path . '/input.srt',
            '-t', '3', '-c:v', 'mpeg4', '-c:s', 'srt', $this->root . '/ana/films/a.mkv',
        ])), $output, $status);
        $this->assertSame(0, $status);
        $subtitle = $this->subtitle($file, ['source' => 'embedded', 'stream_index' => 1, 'format' => 'subrip']);
        $this->watchAs($this->ana);
        $url = $this->started($file)['subtitles'][0]['url'];

        // Nothing was chosen: the first request for it queues the work.
        $this->assertSame('none', $this->row($subtitle)['cache_status']);
        $this->fetch($url)->assertStatus(503);
        $this->work();

        $this->assertServed($url);
    }

    public function testASubtitleLinkedOutOfTheRootIsNeverRead(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->media->file('outside.srt', self::SRT);
        symlink($this->media->path . '/outside.srt', $this->root . '/ana/films/a.en.srt');
        $subtitle = $this->subtitle($file, ['relative_path' => 'a.en.srt']);
        $this->watchAs($this->ana);
        $url = $this->started($file, ['subtitle_id' => $subtitle])['subtitles'][0]['url'];

        try {
            $this->work();
            $this->fail('The job accepted a file outside the media root.');
        } catch (PermanentJobFailure) {
        }

        $this->assertSame('failed', $this->row($subtitle)['cache_status']);
        $this->assertDirectoryDoesNotExist($this->cache . '/subtitles');
        $this->assertRefused($url);
    }

    public function testAForgedCacheNameIsNotDelivered(): void
    {
        $file     = $this->mediaFile('a.mp4');
        $subtitle = $this->subtitle($file, ['relative_path' => 'a.en.srt', 'cache_status' => 'ready', 'cache_name' => '../secret.txt']);
        $this->watchAs($this->ana);

        $this->fetch($this->started($file)['subtitles'][0]['url'])->assertStatus(503);
    }

    public function testRevocationCoversSubtitles(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->media->file('root/ana/films/a.en.srt', self::SRT);
        $subtitle = $this->subtitle($file, ['relative_path' => 'a.en.srt']);
        $this->watchAs($this->ana);
        $session = $this->started($file, ['subtitle_id' => $subtitle]);
        $this->work();
        $url = $session['subtitles'][0]['url'];
        $this->assertServed($url);

        $this->api('DELETE', 'api/v1/playback/' . $session['id'])->assertStatus(204);

        $this->assertRefused($url);
    }

    /** What the worker does with the next job. */
    private function work(): void
    {
        $queue = service('jobQueue');
        $job   = $queue->reserve(['interactive']);
        $this->assertNotNull($job);
        $this->assertSame(ConvertSubtitleJob::TYPE, $job->type);

        try {
            (new ConvertSubtitleJob())->handle($job->payload, new JobContext($queue, $job, 60, static fn (): bool => false));
        } catch (PermanentJobFailure $e) {
            $queue->fail($job, $e->getMessage(), true);

            throw $e;
        }

        $queue->complete($job);
    }

    /** @return array<string, mixed> */
    private function row(int $subtitle): array
    {
        return $this->db->table('subtitles')->where('id', $subtitle)->get()->getRowArray();
    }
}
