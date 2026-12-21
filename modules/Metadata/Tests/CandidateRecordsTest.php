<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * What TMDB sends about titles the server does not have, in answers it asks for anyway, is kept
 * (docs/DATABASE.md, tmdb_candidates): the recommendations of a title and a person's credits.
 *
 * @internal
 */
final class CandidateRecordsTest extends CatalogTestCase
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

    /** @return array<string, mixed> a row of `recommendations` as TMDB sends it (checked 2026-12-21) */
    private static function recommended(int $id, string $title, array $extra = []): array
    {
        return $extra + [
            'adult' => false, 'backdrop_path' => '/b.jpg', 'genre_ids' => [28, 878], 'id' => $id, 'title' => $title,
            'original_language' => 'en', 'original_title' => $title, 'overview' => 'About ' . $title . '.', 'popularity' => 12.5,
            'poster_path' => '/p' . $id . '.jpg', 'release_date' => '2003-05-15', 'softcore' => false, 'video' => false,
            'vote_average' => 7.09, 'vote_count' => 12694, 'media_type' => 'movie',
        ];
    }

    private function lookUpStarWars(array $recommendations): int
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['movie/11'] = ['recommendations' => ['page' => 1, 'results' => $recommendations]] + $this->tmdb->api->routes['movie/11'];
        $this->catalogue($this->library());

        return $this->titleId('Star Wars');
    }

    /** @return array<int, array<string, mixed>> by TMDB id */
    private function candidates(string $kind = 'movie'): array
    {
        $rows = $this->db->table('tmdb_candidates')->where('kind', $kind)->orderBy('tmdb_id')->get()->getResultArray();

        return array_column($rows, null, 'tmdb_id');
    }

    public function testALookupKeepsTheRecommendedRecords(): void
    {
        $id = $this->lookUpStarWars([self::recommended(604, 'The Matrix Reloaded'), self::recommended(605, 'The Matrix Revolutions', ['vote_count' => 0])]);

        $found = $this->candidates();
        $this->assertSame([604, 605], array_map('intval', array_keys($found)));
        $this->assertSame(
            ['The Matrix Reloaded', '2003-05-15', '/p604.jpg', 'About The Matrix Reloaded.', '[28,878]', 7.1, 12694, 'en', null],
            [$found[604]['name'], $found[604]['release_date'], $found[604]['poster_path'], $found[604]['overview'], $found[604]['genre_ids'],
                (float) $found[604]['rating'], (int) $found[604]['votes'], $found[604]['original_language'], $found[604]['imdb_id']],
        );
        // Without votes there is no rating.
        $this->assertNull($found[605]['rating']);
        // The list beside the title is as before.
        $this->assertSame([604, 605], array_map('intval', array_column($this->db->table('title_recommendations')->where('title_id', $id)->orderBy('position')->get()->getResultArray(), 'tmdb_id')));
    }

    public function testAdultAndSoftcoreRowsAreNotKept(): void
    {
        $this->lookUpStarWars([
            self::recommended(604, 'Kept'),
            self::recommended(606, 'Adult', ['adult' => true]),
            self::recommended(607, 'Softcore', ['softcore' => true]),
            ['id' => 608],
        ]);

        $this->assertSame([604], array_map('intval', array_keys($this->candidates())));
    }

    public function testAFullRecordKeepsItsImdbIdWhenARowArrivesLater(): void
    {
        $id = $this->lookUpStarWars([self::recommended(604, 'The Matrix Reloaded')]);
        $this->db->table('tmdb_candidates')->where(['kind' => 'movie', 'tmdb_id' => 604])->update(['imdb_id' => 'tt0234215']);

        $this->tmdb->api->routes['movie/11']['recommendations']['results'] = [self::recommended(604, 'Matrix Reloaded')];
        service('catalogMetadata')->requestRefresh($id);
        \Modules\Metadata\Jobs\FetchRequest::push();
        $this->runJobs();

        $this->assertSame(['Matrix Reloaded', 'tt0234215'], [$this->candidates()[604]['name'], $this->candidates()[604]['imdb_id']]);
    }

    public function testAPersonLookupKeepsTheirTitles(): void
    {
        $this->lookUpStarWars([]);
        $person = (int) $this->db->table('people')->where('name', 'Actor One')->get()->getRow()->id;
        $this->tmdb->api->routes['person/2'] = Fixtures::person(2, 'Actor One') + [
            'biography' => '', 'birthday' => null, 'deathday' => null, 'place_of_birth' => null,
            'combined_credits' => [
                'cast' => [
                    self::recommended(603, 'The Matrix') + ['character' => 'Neo', 'credit_id' => 'a', 'order' => 0],
                    ['adult' => false, 'genre_ids' => [18], 'id' => 70, 'origin_country' => ['US'], 'original_language' => 'en', 'original_name' => 'Palace',
                        'overview' => 'A show.', 'popularity' => 3.0, 'poster_path' => '/s.jpg', 'first_air_date' => '2011-04-17', 'softcore' => false,
                        'name' => 'Palace', 'vote_average' => 8.0, 'vote_count' => 300, 'character' => 'King', 'credit_id' => 'b', 'episode_count' => 12,
                        'first_credit_air_date' => '2011-04-17', 'media_type' => 'tv'],
                ],
                'crew' => [
                    self::recommended(620, 'Directed') + ['credit_id' => 'c', 'department' => 'Directing', 'job' => 'Director'],
                ],
            ],
        ];

        $this->assertTrue(service('personLookup')->request($person));
        // A person's page waits for it: the interactive queue.
        $this->runJobs(['interactive']);

        $this->assertSame([603, 620], array_map('intval', array_keys($this->candidates())));
        $this->assertSame([70], array_map('intval', array_keys($this->candidates('show'))));
        $this->assertSame(['Palace', '2011-04-17', 8.0, 300], [
            $this->candidates('show')[70]['name'], $this->candidates('show')[70]['release_date'],
            (float) $this->candidates('show')[70]['rating'], (int) $this->candidates('show')[70]['votes'],
        ]);

        $filmography = json_decode((string) $this->db->table('people')->where('id', $person)->get()->getRow()->filmography, true);
        $byTitle     = array_column($filmography, null, 'id');
        $this->assertSame([0, null, null], [$byTitle[603]['order'], $byTitle[70]['order'], $byTitle[620]['order']]);
        $this->assertSame(12, $byTitle[70]['episodes']);
    }
}
