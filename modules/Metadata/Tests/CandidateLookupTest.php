<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Jobs\FetchCandidateJob;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * The own record of a title the server does not have, for one a profile liked or wants
 * (fetch_candidate), and the expiry of every candidate record (MET-04).
 *
 * @internal
 */
final class CandidateLookupTest extends CatalogTestCase
{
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

    /** A row from a list, as earlier lookups keep them. */
    private function known(int $tmdbId, string $name): void
    {
        service('metadataRepository')->saveCandidates(
            [new CandidateRecord(TitleKind::Movie, $tmdbId, $name, '2003-05-15', '/p.jpg', null, [28], 7.0, 1000, 'en')],
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
    }

    private function reloaded(): void
    {
        $this->tmdb->api->routes['movie/604'] = [
            'id' => 604, 'title' => 'The Matrix Reloaded', 'release_date' => '2003-05-15', 'imdb_id' => 'tt0234215',
            'vote_average' => 7.09, 'vote_count' => 12694, 'original_language' => 'en', 'genres' => [['id' => 28, 'name' => 'Action'], ['id' => 878, 'name' => 'Science Fiction']],
            'recommendations' => ['page' => 1, 'results' => [
                ['id' => 605, 'title' => 'The Matrix Revolutions', 'release_date' => '2003-11-05', 'genre_ids' => [28], 'vote_average' => 6.7, 'vote_count' => 9000, 'adult' => false],
            ]],
        ] + Fixtures::movie();
    }

    /** @return array<string, mixed>|null */
    private function row(int $tmdbId): ?array
    {
        return $this->db->table('tmdb_candidates')->where(['kind' => 'movie', 'tmdb_id' => $tmdbId])->get()->getRowArray();
    }

    public function testFetchKeepsTheFullRecordAndItsRecommendations(): void
    {
        $this->known(604, 'Reloaded');
        $this->reloaded();

        service('candidateLookup')->fetch('movie', 604);

        $row = $this->row(604);
        $this->assertSame(['The Matrix Reloaded', 'tt0234215', 12694, '[28,878]'], [$row['name'], $row['imdb_id'], (int) $row['votes'], $row['genre_ids']]);
        $this->assertNotNull($row['full_fetched_at']);
        $this->assertSame([605], service('candidateFacts')->recommendationsOf('movie', 604));
        // What it recommends is a candidate too.
        $this->assertSame('The Matrix Revolutions', $this->row(605)['name']);
        $this->assertTrue(service('candidateFacts')->isFresh('movie', 604));
    }

    public function testRequestQueuesOneLookupAndNoneForAFreshRecord(): void
    {
        $this->known(604, 'Reloaded');
        $this->reloaded();
        $lookup = service('candidateLookup');

        $this->assertTrue($lookup->request('movie', 604));
        $this->assertSame(1, $this->db->table('jobs')->where('type', FetchCandidateJob::TYPE)->countAllResults());
        $this->runJobs();

        $this->assertNotNull($this->row(604)['full_fetched_at']);
        $this->assertFalse($lookup->request('movie', 604));
    }

    public function testRequestNeedsAKnownRecordOrAName(): void
    {
        $lookup = service('candidateLookup');

        $this->assertFalse($lookup->request('movie', 777));
        $this->assertTrue($lookup->request('movie', 778, 'A Missing Part'));
        $this->assertSame('A Missing Part', $this->row(778)['name']);
        $this->assertNull($this->row(778)['votes']);
    }

    public function testRequestDoesNothingWithoutAToken(): void
    {
        $this->known(604, 'Reloaded');
        FakeTmdb::reset();

        $this->assertFalse(service('candidateLookup')->request('movie', 604));
        $this->assertSame(0, $this->db->table('jobs')->where('type', FetchCandidateJob::TYPE)->countAllResults());
    }

    public function testAMissingRecordAtTmdbIsNotRetriedAtOnce(): void
    {
        $this->known(609, 'Gone');

        service('candidateLookup')->fetch('movie', 609);

        $this->assertNotNull($this->row(609)['attempted_at']);
        $this->assertNull($this->row(609)['full_fetched_at']);
        $this->assertFalse(service('candidateLookup')->request('movie', 609));
    }

    public function testAnExpiredCandidateGoesWithItsRecommendations(): void
    {
        $this->known(604, 'Reloaded');
        $this->reloaded();
        service('candidateLookup')->fetch('movie', 604);
        $this->db->query('UPDATE ' . $this->db->prefixTable('tmdb_candidates') . " SET fetched_at = datetime('now', '-176 days') WHERE tmdb_id = 604");

        service('metadataRetention')->purge();

        $this->assertNull($this->row(604));
        $this->assertSame(0, $this->db->table('candidate_recommendations')->countAllResults());
        $this->assertNotNull($this->row(605));
        $this->assertSame(['movie:605'], array_keys(service('candidateFacts')->records([['movie', 604], ['movie', 605]])));
    }
}
