<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\Worker;
use Modules\Metadata\Jobs\ScheduleMetadataJob;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * Titles and people looked up before candidate records were kept are asked about once more,
 * so that suggestions do not wait for the six-month refresh (docs/DATABASE.md).
 *
 * @internal
 */
final class CandidateBackfillTest extends CatalogTestCase
{
    private FakeTmdb $tmdb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmdb = new FakeTmdb($this->media->path . '/cache');
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['movie/11']['recommendations'] = ['page' => 1, 'results' => [
            ['id' => 604, 'title' => 'The Matrix Reloaded', 'release_date' => '2003-05-15', 'genre_ids' => [28], 'vote_average' => 7.1, 'vote_count' => 12694, 'adult' => false],
        ]];
        $this->catalogue($this->library());
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();

        parent::tearDown();
    }

    private function schedule(): void
    {
        service('jobQueue')->push(ScheduleMetadataJob::TYPE);
        $worker = new Worker(service('jobQueue'), config(Jobs::class), $this->db);

        for ($round = 0; $round < 2; $round++) {
            while ($worker->runNext(['default'], static fn (): bool => false) !== null) {
                // Until nothing is due.
            }
        }
    }

    /** As the migration leaves a title that was matched earlier. */
    private function matchedBefore(string $attempted): void
    {
        $this->db->query('DELETE FROM ' . $this->db->prefixTable('tmdb_candidates'));
        $this->db->query('UPDATE ' . $this->db->prefixTable('titles') . " SET recommendations_checked = 0, metadata_attempted_at = datetime('now', ?) WHERE kind = 'movie'", [$attempted]);
    }

    public function testALookupMarksTheTitleChecked(): void
    {
        $this->assertSame(1, (int) $this->db->table('titles')->where('id', $this->titleId('Star Wars'))->get()->getRow()->recommendations_checked);
    }

    public function testAMatchedTitleFromBeforeIsLookedUpOnce(): void
    {
        $this->matchedBefore('-2 days');
        $asked = count(array_keys($this->tmdb->api->paths, 'movie/11', true));

        $this->schedule();

        $this->assertSame(1, $this->db->table('tmdb_candidates')->where('tmdb_id', 604)->countAllResults());
        $this->assertSame($asked + 1, count(array_keys($this->tmdb->api->paths, 'movie/11', true)));

        // And not again.
        $requests = count($this->tmdb->api->paths);
        $this->schedule();
        $this->assertCount($requests, $this->tmdb->api->paths);
    }

    public function testAFailedTryWaitsLikeOthers(): void
    {
        $this->matchedBefore('-1 hours');

        $this->assertSame([], service('catalogMetadata')->pending(10));
    }

    public function testAPersonWithAnOldFilmographyIsFetchedAgain(): void
    {
        $person   = (int) $this->db->table('people')->where('name', 'Actor One')->get()->getRow()->id;
        $metadata = service('metadataRepository');
        $this->tmdb->api->routes['person/2'] = Fixtures::person(2, 'Actor One') + ['biography' => '', 'combined_credits' => ['cast' => [], 'crew' => []]];

        $this->assertTrue(service('personLookup')->request($person));
        $this->runJobs(['interactive']);
        $this->assertNull($metadata->personToFetch($person, 150));

        // Fetched yesterday, before filmographies carried what suggestions need.
        $this->db->query('UPDATE ' . $this->db->prefixTable('people') . " SET filmography_version = 0, details_fetched_at = datetime('now', '-1 days'), details_attempted_at = datetime('now', '-7 hours') WHERE id = ?", [$person]);
        $this->assertSame($person, $metadata->personToFetch($person, 150)['id'] ?? null);

        // A try in the last six hours waits, as for anyone.
        $this->db->query('UPDATE ' . $this->db->prefixTable('people') . " SET details_attempted_at = datetime('now', '-1 hours') WHERE id = ?", [$person]);
        $this->assertNull($metadata->personToFetch($person, 150));
    }
}
