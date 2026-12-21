<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * What the answers of TMDB also carry is kept: status, network, tagline, trailer, IMDb id,
 * recommendations, translated texts, the title logo and the photographs of the leading actors.
 *
 * @internal
 */
final class TmdbExtrasTest extends CatalogTestCase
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

    public function testWhatTheAnswerAlsoSaysIsKeptAndReplacedByTheNextAnswer(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $details                             = Fixtures::extras() + $this->tmdb->api->routes['movie/11'];
        $details['credits']['cast'][0]       = ['profile_path' => '/actor.jpg'] + $details['credits']['cast'][0];
        $this->tmdb->api->routes['movie/11'] = $details;
        $this->tmdb->picture('w500/english.png');
        $this->tmdb->picture('w185/actor.jpg');

        $this->catalogue($this->library());

        $id     = $this->titleId('Star Wars');
        $extras = $this->db->table('title_extras')->where('title_id', $id)->get()->getRowArray();
        unset($extras['fetched_at']);
        $this->assertSame([
            'title_id' => $id, 'tagline' => 'A long time ago.', 'status' => 'returning_series', 'original_language' => 'tr',
            'origin_country' => 'TR', 'imdb_id' => 'tt0076759', 'network' => 'TRT 1', 'next_air_date' => '2027-01-08', 'trailer_key' => 'official001',
        ], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $extras));
        $this->assertSame([603, 604], array_map('intval', array_column($this->db->table('title_recommendations')->orderBy('position')->get()->getResultArray(), 'tmdb_id')));
        $this->assertSame(
            [['title_id' => $id, 'locale' => 'ro', 'name' => 'Războiul stelelor', 'overview' => 'Un băiat pleacă de acasă.', 'tagline' => null]],
            array_map(static fn (array $row): array => ['title_id' => (int) $row['title_id']] + $row, $this->db->table('title_translations')->get()->getResultArray()),
        );

        // The logo of the title and the photograph of its actor are downloaded like the poster.
        $images = $this->db->table('images')->where('local_name IS NOT NULL')->orderBy('kind')->get()->getResultArray();
        $this->assertSame(['backdrop', 'logo', 'portrait', 'poster'], array_column($images, 'kind'));
        $person = (int) $this->db->table('people')->where('name', 'Actor One')->get()->getRow()->id;
        $this->assertSame([$person], array_values(array_filter(array_map('intval', array_column($images, 'person_id')))));
        $this->assertSame('/actor.jpg', $this->db->table('people')->where('id', $person)->get()->getRow()->profile_path);

        // The reader's language first, then what the title is described in.
        $facts = service('titleFacts');
        $romanian = $facts->extrasOf($id, 'ro');
        $this->assertSame(['Războiul stelelor', 'Un băiat pleacă de acasă.', 'A long time ago.'], [$romanian['name'], $romanian['overview'], $romanian['tagline']]);
        $this->assertSame([null, null], [$facts->extrasOf($id, 'en')['name'], $facts->extrasOf($id, 'en')['overview']]);
        $this->assertStringStartsWith('/images/', (string) $facts->creditsOf($id, 5)['actors'][0]['photo']);
        $this->assertNull($facts->creditsOf($id)['actors'][0]['photo']);

        // An answer without any of it takes it away again.
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        service('catalogMetadata')->requestRefresh($id);
        \Modules\Metadata\Jobs\FetchRequest::push();
        $this->runJobs();

        $this->assertNull($this->db->table('title_extras')->where('title_id', $id)->get()->getRow()->tagline);
        $this->assertSame(0, $this->db->table('title_recommendations')->countAllResults());
        $this->assertSame(0, $this->db->table('title_translations')->countAllResults());
        $this->assertSame(0, $this->db->table('images')->whereIn('kind', ['logo', 'portrait'])->countAllResults());
    }

    public function testAFileThatNamesAnImdbIdIsThatRecordWithoutASearch(): void
    {
        $this->file('movies/Some Cut tt0133093 (1999).mkv');
        $this->tmdb->movie(603, 'The Matrix', '1999-03-31');
        $this->tmdb->api->routes['find/tt0133093'] = ['movie_results' => [Fixtures::searchMovie(603, 'The Matrix', '1999-03-31')], 'tv_results' => []];
        unset($this->tmdb->api->routes['search/movie']);

        $this->catalogue($this->library());

        $movie = $this->db->table('titles')->where('kind', 'movie')->get()->getRowArray();
        $this->assertSame(['matched', 603, 'The Matrix'], [$movie['metadata_status'], (int) $movie['tmdb_id'], $movie['name']]);
        $this->assertNotContains('search/movie', $this->tmdb->api->paths);
    }

    public function testTheEpisodesAreKeptInTheOtherInterfaceLanguageToo(): void
    {
        $this->file('tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv');
        $this->file('tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E02.mkv', 'two');
        $this->tmdb->api->routes['search/tv'] = Fixtures::page(['id' => 1399, 'name' => 'Game of Thrones', 'first_air_date' => '2011-04-17', 'popularity' => 5.0]);
        $this->tmdb->api->routes['tv/1399']   = Fixtures::show();
        $season                               = ['id' => 3624, 'season_number' => 1, 'name' => 'Season 1', 'air_date' => '2011-04-17', 'overview' => 'Winter.', 'poster_path' => null];
        $this->tmdb->api->routes['tv/1399/season/1'] = $season + ['episodes' => [Fixtures::episode(1), Fixtures::episode(2)]];
        // The second episode has no Romanian text: TMDB answers with the default one.
        $this->tmdb->api->routes['tv/1399/season/1?language=ro'] = $season + ['episodes' => [
            ['name' => 'Episodul 1', 'overview' => 'Se întâmplă lucruri.'] + Fixtures::episode(1),
            Fixtures::episode(2),
        ]];

        $this->catalogue($this->shows());

        $first  = (int) $this->db->table('titles')->where(['kind' => 'episode', 'episode_number' => 1])->get()->getRow()->id;
        $second = (int) $this->db->table('titles')->where(['kind' => 'episode', 'episode_number' => 2])->get()->getRow()->id;
        $this->assertSame('Episode 1', $this->db->table('titles')->where('id', $first)->get()->getRow()->name);
        $this->assertSame(
            [$first => ['name' => 'Episodul 1', 'overview' => 'Se întâmplă lucruri.', 'tagline' => null]],
            service('titleFacts')->translations([$first, $second], 'ro'),
        );
        $this->assertSame([], service('titleFacts')->translations([$first, $second], 'en'));
    }

    public function testAPersonIsLookedUpWhenAskedForAndOnlyThen(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->catalogue($this->library());
        $person = (int) $this->db->table('people')->where('name', 'Actor One')->get()->getRow()->id;
        $this->assertNotContains('person/2', $this->tmdb->api->paths);

        $this->tmdb->api->routes['person/2'] = [
            'id' => 2, 'name' => 'Actor One', 'biography' => 'Born on a farm.', 'birthday' => '1951-09-25', 'deathday' => null,
            'place_of_birth' => 'Oakland', 'profile_path' => '/k.jpg',
            'translations' => ['translations' => [['iso_639_1' => 'ro', 'data' => ['biography' => 'Născut la o fermă.']]]],
        ];
        $this->tmdb->picture('w185/k.jpg');
        $lookup = service('personLookup');

        $this->assertTrue($lookup->request($person));
        // Still on its way, but queued once, where a waiting page is served first.
        $this->assertTrue($lookup->request($person));
        $queued = $this->db->table('jobs')->where('type', 'fetch_person')->get()->getResultArray();
        $this->assertCount(1, $queued);
        $this->assertSame('interactive', $queued[0]['queue']);
        $this->runJobs(['interactive']);

        $facts = service('titleFacts');
        $this->assertSame(['Born on a farm.', '1951-09-25', 'Oakland'], array_values(array_intersect_key($facts->person($person, 'en'), array_flip(['biography', 'birthday', 'placeOfBirth']))));
        $this->assertSame('Născut la o fermă.', $facts->person($person, 'ro')['biography']);
        // A biography in neither the reader's language nor the titles' still says more than none.
        $this->db->table('people')->where('id', $person)->update(['biographies' => json_encode(['de' => 'Auf einer Farm geboren.'])]);
        $this->assertSame('Auf einer Farm geboren.', $facts->person($person, 'ro')['biography']);
        $this->db->table('people')->where('id', $person)->update(['biographies' => json_encode(['en' => 'Born on a farm.', 'ro' => 'Născut la o fermă.'])]);
        $this->assertStringStartsWith('/images/', (string) $facts->person($person, 'en')['photo']);
        $this->assertSame([(int) $this->titleId('Star Wars')], array_keys($facts->person($person, 'en')['credits']));
        // Fresh now: opening the page again asks for nothing.
        $this->assertFalse($lookup->request($person));
        $this->assertCount(1, array_keys($this->tmdb->api->paths, 'person/2', true));

        // A person TMDB no longer has is not asked about on every visit.
        $other = (int) $this->db->table('people')->where('name', 'George')->get()->getRow()->id;
        $this->assertTrue($lookup->request($other));
        $this->runJobs(['interactive']);
        $this->assertFalse($lookup->request($other));
    }

    public function testOnlyTheTitlesWhoseRecordChangedAreLookedUpAgain(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->catalogue($this->library());
        $id      = $this->titleId('Star Wars');
        $fetched = count(array_keys($this->tmdb->api->paths, 'movie/11', true));
        $watch   = service('changeWatch');
        $day     = new \DateTimeImmutable('2026-12-18 09:00:00', new \DateTimeZone('UTC'));

        // Nothing of ours changed: nothing is asked for.
        $this->tmdb->api->routes['movie/changes'] = ['results' => [['id' => 5], ['id' => 6]], 'page' => 1, 'total_pages' => 1];
        $this->tmdb->api->routes['tv/changes']    = ['results' => [['id' => 11]], 'page' => 1, 'total_pages' => 1];
        $this->assertSame(0, $watch->run($day));
        $this->assertSame(['movie' => '2026-12-18', 'show' => '2026-12-18'], array_column($this->db->table('tmdb_change_checks')->orderBy('kind')->get()->getResultArray(), 'checked_on', 'kind'));
        // The first time, since the day before.
        $asked = array_values(array_filter($this->tmdb->api->sent, static fn (array $r): bool => str_contains((string) $r[CURLOPT_URL], '/movie/changes')));
        $this->assertStringContainsString('start_date=2026-12-17&end_date=2026-12-18', (string) $asked[0][CURLOPT_URL]);

        // The record of the movie changed: it is looked up again, and the summary is the new one.
        $this->tmdb->api->routes['movie/changes']        = ['results' => [['id' => 11]], 'page' => 1, 'total_pages' => 1];
        $this->tmdb->api->routes['movie/11']['overview'] = 'A corrected summary.';
        $this->assertSame(1, $watch->run($day->modify('+3 days')));
        $asked = array_values(array_filter($this->tmdb->api->sent, static fn (array $r): bool => str_contains((string) $r[CURLOPT_URL], '/movie/changes')));
        $this->assertStringContainsString('start_date=2026-12-18&end_date=2026-12-21', (string) $asked[1][CURLOPT_URL]);

        \Modules\Metadata\Jobs\FetchRequest::push();
        $this->runJobs();
        $this->assertSame($fetched + 1, count(array_keys($this->tmdb->api->paths, 'movie/11', true)));
        $this->assertSame('A corrected summary.', $this->db->table('titles')->where('id', $id)->get()->getRow()->overview);

        // After a long silence, no further back than TMDB answers for.
        $watch->run($day->modify('+60 days'));
        $asked = array_values(array_filter($this->tmdb->api->sent, static fn (array $r): bool => str_contains((string) $r[CURLOPT_URL], '/movie/changes')));
        $this->assertStringContainsString('start_date=2027-02-03&end_date=2027-02-16', (string) $asked[2][CURLOPT_URL]);
    }
}
