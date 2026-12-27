<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Config\Pms;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Tests\Support\FakeProcessRunner;
use Modules\Metadata\Data\ImageKind;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Playback\Services\Thumbnails\EpisodeFrames;

/**
 * The picture of an episode TMDB has none of: one frame of its file, taken by the worker, made
 * again when the file changes and given up for TMDB's own picture when there is one.
 *
 * @internal
 */
final class EpisodeFramesTest extends ActivityTestCase
{
    private FakeProcessRunner $ffmpeg;
    private bool $fails = false;

    private function frames(): EpisodeFrames
    {
        $this->ffmpeg = new FakeProcessRunner(function (array $command): ProcessResult {
            if ($this->fails) {
                return new ProcessResult(1, '', "Invalid data\n");
            }

            imagejpeg(imagecreatetruecolor(640, 360), (string) end($command));

            return new ProcessResult(0, '');
        });

        return new EpisodeFrames($this->db, $this->ffmpeg, new MediaRoots(config(Pms::class)->mediaRoots), 'ffmpeg', config(Pms::class)->cachePath, service('catalogMetadata'), service('episodeStills'));
    }

    /** @return array{episode: int, file: int} */
    private function episode(): array
    {
        $show = $this->show('Tale', ['1x1']);
        $this->db->table('titles')->where('id', $show['episodes']['1x1'])->update(['metadata_status' => 'matched']);

        return ['episode' => $show['episodes']['1x1'], 'file' => $show['files']['1x1']];
    }

    /** @return array<string, mixed>|null */
    private function still(int $titleId): ?array
    {
        return $this->db->table('images')->where(['title_id' => $titleId, 'kind' => 'still'])->get()->getRowArray();
    }

    public function testOneFrameBecomesTheStillOfTheEpisodeAndIsMadeOnce(): void
    {
        ['episode' => $episode] = $this->episode();
        $frames = $this->frames();

        $this->assertSame(1, $frames->runBatch());

        $command = $this->ffmpeg->calls[0]['command'];
        $this->assertSame(['-frames:v', '1'], array_slice($command, (int) array_search('-frames:v', $command, true), 2));
        // A ten-minute file: a fifth of the way in, past the opening titles.
        $this->assertSame('120.000', $command[array_search('-ss', $command, true) + 1]);

        $still = $this->still($episode);
        $this->assertSame('frame', $still['source']);
        $this->assertSame(640, (int) $still['width']);
        $this->assertFileExists($this->cache . '/' . $still['local_name']);
        $this->assertArrayHasKey($episode, service('titleArtwork')->urls([$episode], 'still'));
        $this->assertSame([], glob($this->cache . '/thumbnails/.frame-*') ?: []);
        // Never asked of TMDB.
        $this->assertSame([], (new ImageRepository($this->db))->waiting(10, 30));

        $this->assertSame(0, $frames->runBatch());
    }

    public function testAChangedFileGetsANewFrameAtANewAddress(): void
    {
        ['episode' => $episode, 'file' => $file] = $this->episode();
        $frames = $this->frames();
        $frames->runBatch();
        $first = (int) $this->still($episode)['id'];

        $this->db->table('media_files')->where('id', $file)->update(['size_bytes' => 999]);

        $this->assertSame(1, $frames->runBatch());
        $this->assertGreaterThan($first, (int) $this->still($episode)['id']);
    }

    public function testAFailureIsNotTriedAgainUntilTheFileChanges(): void
    {
        ['episode' => $episode] = $this->episode();
        $this->fails = true;
        $frames      = $this->frames();

        $this->assertSame(1, $frames->runBatch());
        $this->assertNull($this->still($episode)['local_name']);
        $this->assertSame(0, $frames->runBatch());
    }

    public function testTheStillOfTmdbIsKeptAndTakesThePlaceOfAFrame(): void
    {
        ['episode' => $episode] = $this->episode();
        $frames = $this->frames();
        $frames->runBatch();
        $images = new ImageRepository($this->db);

        // TMDB still has none: the frame stays.
        $images->want($episode, ImageKind::Still, null);
        $this->assertSame('frame', $this->still($episode)['source']);

        $images->want($episode, ImageKind::Still, '/still.jpg');
        $this->assertSame('tmdb', $this->still($episode)['source']);
        $this->assertSame(0, $frames->runBatch());
    }

    public function testEpisodesNotMatchedAreLeftAlone(): void
    {
        $this->show('Unknown', ['1x1']);

        $this->assertSame(0, $this->frames()->runBatch());
        $this->assertSame([], $this->ffmpeg->calls);
    }
}
