<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Metadata\Jobs\FetchRequest;
use Modules\Metadata\Jobs\ScheduleMetadataJob;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * Collections of movies (BRW-08): which one a movie belongs to follows what TMDB
 * says about it, including after a person corrected the record.
 *
 * @internal
 */
final class CollectionSyncTest extends CatalogTestCase
{
    private const GODFATHER = 230;

    private FakeTmdb $tmdb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmdb = new FakeTmdb($this->media->path . '/cache');
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();

        parent::tearDown();
    }

    public function testMoviesOfOneSeriesShareACollectionWithItsDescriptionAndPictures(): void
    {
        $this->godfather();

        $collections = $this->db->table('collections')->get()->getResultArray();
        $this->assertCount(1, $collections);
        $this->assertSame(self::GODFATHER, (int) $collections[0]['tmdb_id']);
        $this->assertSame('The Godfather Collection', $collections[0]['name']);
        $this->assertSame('All of The Godfather Collection.', $collections[0]['overview']);
        $this->assertNotNull($collections[0]['details_fetched_at']);

        foreach ($this->movies() as $movie) {
            $this->assertSame((int) $collections[0]['id'], (int) $movie['collection_id'], $movie['name']);
        }

        $images = $this->db->table('images')->where('collection_id', $collections[0]['id'])->orderBy('kind')->get()->getResultArray();
        $this->assertSame(['backdrop', 'poster'], array_column($images, 'kind'));

        foreach ($images as $image) {
            $this->assertNull($image['title_id']);
            $this->assertFileExists($this->media->path . '/cache/' . $image['local_name']);
        }

        // Described once, however many movies belong to it, and with the same token as the rest.
        $this->assertSame(1, count(array_keys($this->tmdb->api->paths, 'collection/' . self::GODFATHER, true)));
    }

    public function testAMovieOfNoCollectionHasNone(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['movie/11']['belongs_to_collection'] = null;

        $this->catalogue($this->library());

        $this->assertSame(0, $this->db->table('collections')->countAllResults());
        $this->assertNull($this->movies()[0]['collection_id']);
        $this->assertNotContains('collection/0', $this->tmdb->api->paths);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableCollections(): iterable
    {
        yield 'no number' => [['name' => 'Nameless Numbers']];
        yield 'a text as number' => [['id' => 'seven', 'name' => 'Seven']];
        yield 'no name' => [['id' => 7]];
        yield 'a list' => [[1, 2]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableCollections')]
    public function testACollectionTheAnswerDoesNotDescribeIsIgnored(mixed $answer): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['movie/11']['belongs_to_collection'] = $answer;

        $this->catalogue($this->library());

        $this->assertSame('matched', $this->movies()[0]['metadata_status']);
        $this->assertSame(0, $this->db->table('collections')->countAllResults());
    }

    public function testACollectionTmdbCannotDescribeStillGroupsItsMoviesAndIsAskedAgainLater(): void
    {
        $this->godfather(describe: false);

        $collection = $this->db->table('collections')->get()->getRowArray();
        $this->assertSame('The Godfather Collection', $collection['name']);
        $this->assertNull($collection['overview']);
        $this->assertNull($collection['details_fetched_at']);
        $this->assertSame('matched', $this->movies()[0]['metadata_status']);

        // Not at once again, but when it has waited.
        $asked = count($this->tmdb->api->paths);
        $this->lookUp();
        $this->assertCount($asked, $this->tmdb->api->paths);

        $this->tmdb->api->routes['collection/' . self::GODFATHER] = ['id' => self::GODFATHER, 'name' => 'The Godfather Collection', 'overview' => 'Described now.'];
        $this->db->query('UPDATE ' . $this->db->prefixTable('collections') . " SET details_attempted_at = now() - interval '2 days'");
        $this->lookUp();

        $this->assertSame('Described now.', $this->db->table('collections')->get()->getRowArray()['overview']);
    }

    public function testMoviesMatchedBeforeCollectionsExistedAreAskedOnceMore(): void
    {
        $this->godfather();
        // As the migration leaves a movie that was matched earlier.
        $this->db->query('UPDATE ' . $this->db->prefixTable('titles') . " SET collection_id = NULL, collection_checked = false, metadata_attempted_at = now() - interval '2 days'");
        $this->db->query('DELETE FROM ' . $this->db->prefixTable('collections'));
        $asked = count(array_keys($this->tmdb->api->paths, 'movie/238', true));

        $this->schedule();

        $this->assertSame(1, $this->db->table('collections')->countAllResults());
        $this->assertSame([true, true], array_map(static fn (array $m): bool => $m['collection_id'] !== null, $this->movies()));
        $this->assertSame($asked + 1, count(array_keys($this->tmdb->api->paths, 'movie/238', true)));

        // And not again.
        $requests = count($this->tmdb->api->paths);
        $this->schedule();
        $this->assertCount($requests, $this->tmdb->api->paths);
    }

    public function testACorrectedRecordMovesTheMovieToItsOwnCollection(): void
    {
        $this->godfather();
        $this->tmdb->partOf(9999, 'Another Series', 500, 'Something Else', '1990-01-01');
        $movie = $this->movieNamed('The Godfather');

        service('titleCorrections')->choose((int) $movie['id'], 500);

        // What the old record said is gone with it, until the new one is fetched.
        $this->assertNull($this->movieNamed('The Godfather')['collection_id']);

        $this->lookUp();

        $movie = $this->movieNamed('Something Else');
        $this->assertSame(9999, (int) $this->db->table('collections')->where('id', $movie['collection_id'])->get()->getRowArray()['tmdb_id']);
        $this->assertSame('The Godfather Part II', $this->movieNamed('The Godfather Part II')['name']);
        $this->assertNotNull($this->movieNamed('The Godfather Part II')['collection_id']);
        $this->assertTrue($movie['match_locked'] === 't' || $movie['match_locked'] === true);
    }

    public function testAMovieLeftWithoutARecordLeavesItsCollectionAndTheLastOneTakesTheCollectionAlong(): void
    {
        $this->godfather();
        $files = $this->pictureFiles();
        $this->assertNotSame([], $files);

        foreach ($this->movies() as $movie) {
            service('titleCorrections')->withoutRecord((int) $movie['id']);
        }

        foreach ($this->movies() as $movie) {
            $this->assertNull($movie['collection_id']);
        }

        // Nothing refers to the collection any more: the next tidy-up deletes it and its pictures.
        $this->schedule();
        $this->assertSame(0, $this->db->table('collections')->countAllResults());
        $this->assertSame(0, $this->db->table('images')->where('collection_id IS NOT NULL')->countAllResults());
    }

    public function testNothingOfACollectionRemainsAfterSixMonthsWithoutTmdb(): void
    {
        $this->godfather();
        $this->tmdb->api->down      = true;
        $this->tmdb->pictures->down = true;

        $this->db->query('UPDATE ' . $this->db->prefixTable('titles') . " SET metadata_fetched_at = metadata_fetched_at - interval '181 days', metadata_attempted_at = NULL");
        $this->db->query('UPDATE ' . $this->db->prefixTable('collections') . " SET fetched_at = fetched_at - interval '181 days'");
        $this->db->query('UPDATE ' . $this->db->prefixTable('images') . " SET fetched_at = fetched_at - interval '181 days', attempted_at = NULL");
        $this->db->query('UPDATE ' . $this->db->prefixTable('jobs') . " SET available_at = now() WHERE status = 'queued'");

        $this->schedule();

        $this->assertSame(0, $this->db->table('collections')->countAllResults());
        $this->assertSame(0, $this->db->table('images')->countAllResults());
        $this->assertSame([], $this->pictureFiles());

        foreach ($this->movies() as $movie) {
            $this->assertNull($movie['collection_id']);
            $this->assertSame('pending', $movie['metadata_status']);
        }
    }

    /** The two first films, matched and described. */
    private function godfather(bool $describe = true): void
    {
        $this->file('movies/The Godfather (1972).mkv');
        $this->file('movies/The Godfather Part II (1974).mkv');
        $this->tmdb->partOf(self::GODFATHER, 'The Godfather Collection', 238, 'The Godfather', '1972-03-14');
        $this->tmdb->partOf(self::GODFATHER, 'The Godfather Collection', 240, 'The Godfather Part II', '1974-12-20');

        if (! $describe) {
            unset($this->tmdb->api->routes['collection/' . self::GODFATHER]);
        }

        $this->catalogue($this->library());

        foreach ($this->movies() as $movie) {
            $this->assertSame('matched', $movie['metadata_status'], $movie['recognized_name']);
        }
    }

    private function lookUp(): void
    {
        FetchRequest::push();
        $this->runJobs();
    }

    private function schedule(): void
    {
        service('jobQueue')->push(ScheduleMetadataJob::TYPE);
        $worker = new \Modules\Jobs\Services\Worker(service('jobQueue'), config(\Modules\Jobs\Config\Jobs::class), $this->db);

        // The lookup it queues may be queued for a moment later.
        for ($round = 0; $round < 2; $round++) {
            while ($worker->runNext(['default'], static fn (): bool => false) !== null) {
                // Until nothing is due.
            }

            $this->db->query('UPDATE ' . $this->db->prefixTable('jobs') . " SET available_at = now() WHERE status = 'queued'");
        }
    }

    /**
     * @return list<array<string, mixed>> by name
     */
    private function movies(): array
    {
        return $this->db->table('titles')->where('kind', 'movie')->orderBy('recognized_name')->get()->getResultArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function movieNamed(string $name): array
    {
        $row = $this->db->table('titles')->where(['kind' => 'movie', 'name' => $name])->get()->getRowArray();
        $this->assertNotNull($row, $name);

        return $row;
    }

    /**
     * @return list<string>
     */
    private function pictureFiles(): array
    {
        $files = glob($this->media->path . '/cache/artwork/*/*') ?: [];
        sort($files);

        return $files;
    }
}
