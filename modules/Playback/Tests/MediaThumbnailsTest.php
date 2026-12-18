<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Config\Pms;
use Config\Services;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Library\Process\ProcessResult;
use Modules\Playback\Services\Thumbnails\MediaThumbnails;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Tests\Support\FakeProcessRunner;

/**
 * The seek-bar pictures: made by the worker below the cache directory, made again when the file
 * changes, never tried again after a failure until then, and served only through a grant of the
 * same file.
 *
 * @internal
 */
final class MediaThumbnailsTest extends ActivityTestCase
{
    private FakeProcessRunner $ffmpeg;

    /** Sheets the pretend FFmpeg writes for each file, by name; 0 for a failure. */
    private array $sheets = [];

    private function thumbnails(): MediaThumbnails
    {
        // Writes what FFmpeg would: sheets of 10 × 10 frames of 160 × 90.
        $this->ffmpeg = new FakeProcessRunner(function (array $command): ProcessResult {
            $input  = $command[array_search('-i', $command, true) + 1];
            $sheets = $this->sheets[basename($input)] ?? 1;

            if ($sheets === 0) {
                return new ProcessResult(1, '', "Invalid data found when processing input\n");
            }

            for ($n = 1; $n <= $sheets; $n++) {
                $image = imagecreatetruecolor(1600, 900);
                imagejpeg($image, sprintf(str_replace('%03d', '%03d', (string) end($command)), $n));
            }

            return new ProcessResult(0, '');
        });

        $service = new MediaThumbnails($this->db, $this->ffmpeg, new MediaRoots(config(Pms::class)->mediaRoots), 'ffmpeg', config(Pms::class)->cachePath);
        Services::injectMock('mediaThumbnails', $service);
        Services::resetSingle('playback');

        return $service;
    }

    public function testSheetsAreMadeBelowTheCacheAndOnlyFromKeyFrames(): void
    {
        $film       = $this->mediaFile('film.mp4');
        $this->sheets = ['film.mp4' => 2];
        $thumbnails = $this->thumbnails();

        $this->assertSame(1, $thumbnails->runBatch());

        $command = $this->ffmpeg->calls[0]['command'];
        $this->assertSame(['-threads', '1'], array_slice($command, (int) array_search('-threads', $command, true), 2));
        $this->assertSame(['-skip_frame', 'nokey'], array_slice($command, (int) array_search('-skip_frame', $command, true), 2));
        $this->assertStringStartsWith($this->cache . '/thumbnails/.part-', (string) end($command));
        $this->assertStringContainsString('tile=10x10', $command[array_search('-vf', $command, true) + 1]);

        // A ten-minute film: 60 frames, on the first of two sheets the stand-in made.
        $this->assertSame(['interval_ms' => 10_000, 'width' => 160, 'height' => 90, 'columns' => 10, 'rows' => 10, 'count' => 60, 'sheets' => 2], $thumbnails->of($film));
        $directory = (string) $this->db->table('media_thumbnails')->where('media_file_id', $film)->get()->getRow()->directory;
        $this->assertFileExists($this->cache . '/' . $directory . '/sheet-002.jpg');
        $this->assertSame([], glob($this->cache . '/thumbnails/.part-*') ?: []);
        // Nothing beside the media.
        $this->assertSame(['film.mp4'], array_values(array_diff(scandir($this->root . '/ana/films') ?: [], ['.', '..'])));

        // Nothing is made again until the file changes; then the old sheets go.
        $this->assertSame(0, $thumbnails->runBatch());
        $this->db->table('media_files')->where('id', $film)->update(['size_bytes' => 999]);
        $this->assertSame(1, $thumbnails->runBatch());
        $this->assertDirectoryDoesNotExist($this->cache . '/' . $directory);
    }

    public function testAFailureIsRecordedAndNotTriedAgainUntilTheFileChanges(): void
    {
        $broken       = $this->mediaFile('broken.mp4');
        $this->sheets = ['broken.mp4' => 0];
        $thumbnails   = $this->thumbnails();

        $this->assertSame(1, $thumbnails->runBatch());
        $this->assertNull($thumbnails->of($broken));
        $this->assertSame('failed', $this->db->table('media_thumbnails')->where('media_file_id', $broken)->get()->getRow()->status);
        $this->assertSame(['files' => 1, 'ready' => 0, 'failed' => 1], $thumbnails->counts());

        $this->assertSame(0, $thumbnails->runBatch());
        $this->assertCount(1, $this->ffmpeg->calls);
        $this->assertSame([], glob($this->cache . '/thumbnails/.part-*') ?: []);
    }

    public function testFilesWithoutPictureOrLengthAreLeftAlone(): void
    {
        $this->mediaFile('radio.mp4', [$this->audio(1)]);
        $unknown = $this->mediaFile('unknown.mp4');
        $this->db->table('media_files')->where('id', $unknown)->update(['duration_ms' => null]);

        $this->assertSame(0, $this->thumbnails()->runBatch());
        $this->assertSame([], $this->ffmpeg->calls);
    }

    public function testAMissingFileOrALostCacheLeavesNothingStale(): void
    {
        $film         = $this->mediaFile('film.mp4');
        $other        = $this->mediaFile('other.mp4');
        $this->sheets = ['film.mp4' => 1, 'other.mp4' => 1];
        $thumbnails   = $this->thumbnails();
        $thumbnails->runBatch();
        $filmFolder  = (string) $this->db->table('media_thumbnails')->where('media_file_id', $film)->get()->getRow()->directory;
        $otherFolder = (string) $this->db->table('media_thumbnails')->where('media_file_id', $other)->get()->getRow()->directory;

        // The film is gone from the disk; the other one's pictures were lost with the cache.
        $this->db->table('media_files')->where('id', $film)->update(['status' => 'missing', 'missing_since' => '2026-12-01 00:00:00']);
        array_map('unlink', glob($this->cache . '/' . $otherFolder . '/*') ?: []);
        rmdir($this->cache . '/' . $otherFolder);

        $this->assertSame(1, $thumbnails->runBatch());
        $this->assertNull($thumbnails->of($film));
        $this->assertDirectoryDoesNotExist($this->cache . '/' . $filmFolder);
        $this->assertNotNull($thumbnails->of($other));
    }

    public function testThePlayerGetsTheSheetsThroughItsGrantOnly(): void
    {
        $film         = $this->mediaFile('film.mp4');
        $plain        = $this->mediaFile('plain.mp4');
        $this->sheets = ['film.mp4' => 1];
        $this->thumbnails()->runBatch();
        $this->db->table('media_thumbnails')->where('media_file_id', $plain)->delete();

        $this->watchAs($this->ana);
        $session = $this->started($film);
        $this->assertSame(['interval_ms' => 10_000, 'width' => 160, 'height' => 90, 'columns' => 10, 'rows' => 10, 'count' => 60], array_diff_key($session['thumbnails'], ['urls' => true]));
        $this->assertCount(1, $session['thumbnails']['urls']);
        $sheet = $session['thumbnails']['urls'][0];
        $this->assertMatchesRegularExpression('#^/stream/[^/]+/thumbnails/sheet-001\.jpg$#D', $sheet);

        $response = $this->fetch($sheet);
        $response->assertStatus(200);
        $this->assertSame('image/jpeg', $response->response()->getHeaderLine('Content-Type'));
        $this->assertMatchesRegularExpression('#^/_cache/thumbnails/\d+-[0-9a-f]{12}/sheet-001\.jpg$#D', $response->response()->getHeaderLine('X-Accel-Redirect'));

        // Another sheet number, another name, another file's grant, a revoked grant: nothing.
        $this->fetch(str_replace('sheet-001', 'sheet-002', $sheet))->assertStatus(404);
        $this->fetch(str_replace('sheet-001.jpg', 'sheet-1.jpg', $sheet))->assertStatus(404);
        $this->fetch(str_replace('sheet-001.jpg', 'sheet-000.jpg', $sheet))->assertStatus(404);
        $other = $this->started($plain);
        $this->assertNull($other['thumbnails']);
        $this->fetch(preg_replace('#/stream/[^/]+/#', '/stream/' . explode('/', $other['url'])[2] . '/', $sheet))->assertStatus(404);
        $this->fetch('/stream/not-a-token/thumbnails/sheet-001.jpg')->assertStatus(404);
    }

    public function testTheJobIsAHousekeepingJobBehindScans(): void
    {
        $schedule = config(\Modules\Jobs\Config\Jobs::class)->schedule['make-thumbnails'] ?? null;

        $this->assertSame(['type' => 'make_thumbnails', 'everyMinutes' => 5, 'priority' => -10], $schedule);
        $this->assertSame(\Modules\Playback\Jobs\ThumbnailJob::class, config(\Modules\Jobs\Config\Jobs::class)->handlers['make_thumbnails'] ?? null);
    }
}
