<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\I18n\Time;
use InvalidArgumentException;
use Modules\Metadata\Data\Credit;
use Modules\Metadata\Data\CreditRole;
use Modules\Metadata\Data\ImageKind;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Tests\Support\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class TmdbProviderTest extends MetadataTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Time::setTestNow('2026-12-04 10:00:00', 'UTC');
    }

    public function testSearchesMoviesByTitleAndYear(): void
    {
        $this->transport->respond(Fixtures::page(Fixtures::searchMovie(11, 'Star Wars', '1977-05-25')));

        $results = $this->provider()->searchMovies(' Star Wars ', 1977);

        $this->assertStringStartsWith('https://api.themoviedb.org/3/search/movie?', $this->transport->url());
        $this->assertSame(
            ['language' => 'en-US', 'query' => 'Star Wars', 'include_adult' => 'false', 'page' => '1', 'primary_release_year' => '1977'],
            $this->transport->query(),
        );
        $this->assertSame(11, $results[0]->id);
        $this->assertSame(1977, $results[0]->year);
        $this->assertSame('/poster11.jpg', $results[0]->posterPath);
        $this->assertSame('2026-12-04T10:00:00+00:00', $results[0]->fetchedAt->format(DATE_ATOM));
    }

    public function testSearchesShowsByFirstAirYear(): void
    {
        $this->transport->respond(Fixtures::page(['id' => 1399, 'name' => 'Game of Thrones', 'original_name' => 'Game of Thrones', 'first_air_date' => '']));

        $results = $this->provider()->searchShows('Game of Thrones', 2011);

        $this->assertStringStartsWith('https://api.themoviedb.org/3/search/tv?', $this->transport->url());
        $this->assertSame('2011', $this->transport->query()['first_air_date_year']);
        $this->assertNull($results[0]->releaseDate);
        $this->assertNull($results[0]->year);
    }

    public function testBlankSearchMakesNoRequest(): void
    {
        $this->assertSame([], $this->provider()->searchMovies('   '));
        $this->assertSame([], $this->transport->sent);
    }

    public function testReadsAMovieWithCreditsAndCertification(): void
    {
        $this->transport->respond(Fixtures::movie());

        $movie = $this->provider()->movie(11);

        $this->assertSame('credits,release_dates,videos,images,recommendations,translations', $this->transport->query()['append_to_response']);
        $this->assertSame('Star Wars', $movie->name);
        $this->assertSame(121 * 60_000, $movie->runtimeMs);
        $this->assertSame(8.2, $movie->rating);
        $this->assertSame('PG', $movie->contentRating);
        $this->assertSame(['Adventure', 'Action'], array_column($movie->genres, 'name'));
        $this->assertSame(
            [[2, CreditRole::Actor, 'Luke'], [1, CreditRole::Director, null], [1, CreditRole::Writer, null]],
            array_map(static fn (Credit $c): array => [$c->personId, $c->role, $c->characterName], $movie->credits),
        );
        $this->assertSame('2026-12-04T10:00:00+00:00', $movie->fetchedAt->format(DATE_ATOM));
    }

    public function testReadsAShowWithSeasonsAndAggregateCredits(): void
    {
        $this->transport->respond(Fixtures::show());

        $show = $this->provider()->show(1399);

        $this->assertSame('aggregate_credits,content_ratings,external_ids,videos,images,recommendations,translations', $this->transport->query()['append_to_response']);
        $this->assertSame(2011, $show->year);
        $this->assertNull($show->overview);
        $this->assertSame('TV-MA', $show->contentRating);
        $this->assertSame([0, 1], array_column($show->seasons, 'seasonNumber'));
        $this->assertNull($show->seasons[0]->airDate);
        $this->assertSame('Arya / No One', $show->credits[0]->characterName);
        $this->assertSame([CreditRole::Actor, CreditRole::Director, CreditRole::Writer], array_column($show->credits, 'role'));
    }

    public function testReadsWhatTheSameAnswerAlsoSaysAboutATitle(): void
    {
        $this->transport->respond(Fixtures::extras() + Fixtures::show());

        $extras = $this->provider()->show(1399)->extras;

        $this->assertSame('en,null', $this->transport->query()['include_image_language']);
        $this->assertSame('en', $this->transport->query()['include_video_language']);
        $this->assertSame('A long time ago.', $extras->tagline);
        $this->assertSame('returning_series', $extras->status);
        $this->assertSame(['tr', 'TR', 'tt0076759', 'TRT 1', '2027-01-08'], [$extras->originalLanguage, $extras->originCountry, $extras->imdbId, $extras->network, $extras->nextAirDate]);
        // The official YouTube trailer, not a teaser, a fan cut or another site.
        $this->assertSame('official001', $extras->trailerKey);
        // In the language asked for; a vector drawing and other languages are left out.
        $this->assertSame('/english.png', $extras->logoPath);
        $this->assertSame([603, 604], $extras->recommendations);
        // Only the other interface languages, and of those the first region that says anything.
        $this->assertSame(['ro' => ['name' => 'Războiul stelelor', 'overview' => 'Un băiat pleacă de acasă.', 'tagline' => null]], $extras->translations);
    }

    public function testATitleWithoutAnyOfItHasEmptyExtras(): void
    {
        $this->transport->respond(Fixtures::movie());

        $extras = $this->provider()->movie(11)->extras;

        $this->assertNull($extras->tagline);
        $this->assertNull($extras->trailerKey);
        $this->assertNull($extras->logoPath);
        $this->assertSame([], $extras->recommendations);
        $this->assertSame([], $extras->translations);
    }

    public function testReadsAPersonWithTheBiographiesOfTheInterfaceLanguages(): void
    {
        $this->transport->respond([
            'id' => 6384, 'name' => 'Keanu Reeves', 'biography' => 'A Canadian actor.', 'birthday' => '1964-09-02', 'deathday' => null,
            'place_of_birth' => 'Beirut, Lebanon', 'profile_path' => '/k.jpg',
            'translations' => ['translations' => [
                ['iso_639_1' => 'ro', 'data' => ['biography' => 'Un actor canadian.']],
                ['iso_639_1' => 'fr', 'data' => ['biography' => 'Un acteur.']],
            ]],
        ]);

        $person = $this->provider()->person(6384);

        $this->assertStringEndsWith('/person/6384?language=en-US&append_to_response=translations%2Ccombined_credits', $this->transport->url());
        $this->assertSame(['en' => 'A Canadian actor.', 'ro' => 'Un actor canadian.'], $person->biographies);
        $this->assertSame(['1964-09-02', null, 'Beirut, Lebanon', '/k.jpg'], [$person->birthday, $person->deathday, $person->placeOfBirth, $person->profilePath]);
        $this->assertNull($person->imdbId);
        $this->assertSame([], $person->filmography);
    }

    public function testReadsEveryMovieAndShowAPersonIsCreditedIn(): void
    {
        $this->transport->respond([
            'id' => 6384, 'name' => 'Keanu Reeves', 'imdb_id' => 'nm0000206',
            'combined_credits' => [
                'cast' => [
                    ['media_type' => 'movie', 'id' => 603, 'title' => 'The Matrix', 'release_date' => '1999-03-30', 'character' => 'Neo', 'poster_path' => '/m.jpg', 'order' => 2],
                    // A guest of a talk show did not act in it.
                    ['media_type' => 'tv', 'id' => 1, 'name' => 'Talk Tonight', 'first_air_date' => '2015-01-01', 'character' => 'Self', 'genre_ids' => [10767]],
                    // A show lists them once for each role.
                    ['media_type' => 'tv', 'id' => 70, 'name' => 'Palace', 'first_air_date' => '2011-04-17', 'character' => 'A', 'episode_count' => 3, 'genre_ids' => [18]],
                    ['media_type' => 'tv', 'id' => 70, 'name' => 'Palace', 'first_air_date' => '2011-04-17', 'character' => 'B', 'episode_count' => 2],
                    ['media_type' => 'movie', 'id' => 9, 'title' => 'Not Kept', 'release_date' => '2001-01-01', 'adult' => true],
                    // Appearances as themselves and old footage are not roles.
                    ['media_type' => 'movie', 'id' => 13, 'title' => 'A Portrait', 'release_date' => '2024-01-01', 'character' => 'Self (archive footage)'],
                    ['media_type' => 'movie', 'id' => 14, 'title' => 'An Evening', 'release_date' => '2023-01-01', 'character' => 'Himself'],
                    ['media_type' => 'movie', 'id' => 15, 'title' => 'Old Reels', 'release_date' => '2022-01-01', 'character' => 'Johnny (archive footage)'],
                    ['media_type' => 'movie', 'id' => 10, 'title' => 'Undated', 'release_date' => '', 'poster_path' => 'no-slash.jpg'],
                    ['media_type' => 'person', 'id' => 11, 'name' => 'Not A Title'],
                    ['media_type' => 'movie', 'id' => 12, 'release_date' => '2002-01-01'],
                ],
                'crew' => [
                    ['media_type' => 'movie', 'id' => 603, 'title' => 'The Matrix', 'release_date' => '1999-03-30', 'department' => 'Directing', 'job' => 'Director'],
                    ['media_type' => 'movie', 'id' => 20, 'title' => 'Script', 'release_date' => '2005-06-01', 'department' => 'Writing', 'job' => 'Screenplay'],
                    ['media_type' => 'movie', 'id' => 20, 'title' => 'Script', 'release_date' => '2005-06-01', 'department' => 'Writing', 'job' => 'Story'],
                    ['media_type' => 'movie', 'id' => 21, 'title' => 'Produced', 'release_date' => '2020-01-01', 'department' => 'Production', 'job' => 'Producer'],
                ],
            ],
        ]);

        $person = $this->provider()->person(6384);

        $this->assertSame('nm0000206', $person->imdbId);
        $this->assertSame([
            ['show', 70, 'Palace', 2011, 'actor', 'A / B', null, 5, null],
            ['movie', 20, 'Script', 2005, 'writer', null, null, null, null],
            ['movie', 603, 'The Matrix', 1999, 'actor', 'Neo', '/m.jpg', null, 2],
            ['movie', 603, 'The Matrix', 1999, 'director', null, null, null, null],
            ['movie', 10, 'Undated', null, 'actor', null, null, null, null],
        ], array_map(static fn ($entry): array => array_values($entry->toArray()), $person->filmography));
    }

    public function testListsEveryNameATitleIsKnownBy(): void
    {
        $this->transport->respond([
            'id' => 70, 'name' => 'The Last Emperor', 'original_name' => 'Payitaht Abdülhamid',
            'alternative_titles' => ['results' => [['iso_3166_1' => 'TR', 'title' => 'Payitaht']]],
            'translations'       => ['translations' => [['iso_639_1' => 'ro', 'data' => ['name' => 'Ultimul împărat', 'overview' => 'x']], ['iso_639_1' => 'de', 'data' => ['name' => '']]]],
        ]);

        $this->assertSame(['The Last Emperor', 'Payitaht Abdülhamid', 'Payitaht', 'Ultimul împărat'], $this->provider()->names(TitleKind::Show, 70));
        $this->assertStringContainsString('/tv/70?', $this->transport->url());
    }

    public function testFindsTheRecordOfAnImdbId(): void
    {
        $this->transport->respond(['movie_results' => [Fixtures::searchMovie(603, 'The Matrix', '1999-03-31')], 'tv_results' => []])
            ->respond(['movie_results' => [Fixtures::searchMovie(603, 'The Matrix', '1999-03-31')], 'tv_results' => []]);

        $this->assertSame(603, $this->provider()->byImdbId(TitleKind::Movie, 'tt0133093')?->id);
        $this->assertStringContainsString('/find/tt0133093?', $this->transport->url());
        $this->assertSame('imdb_id', $this->transport->query()['external_source']);
        // A movie's id is not a show.
        $this->assertNull($this->provider()->byImdbId(TitleKind::Show, 'tt0133093'));
        // Anything else is never sent.
        $this->assertNull($this->provider()->byImdbId(TitleKind::Movie, 'tt1/../x'));
        $this->assertCount(2, $this->transport->sent);
    }

    public function testFindsTheRecordOfATvdbNumber(): void
    {
        $this->transport->respond(['movie_results' => [], 'tv_results' => [Fixtures::searchShow(1399, 'Game of Thrones', '2011-04-17')]]);

        $this->assertSame(1399, $this->provider()->byTvdbId(TitleKind::Show, 121361)?->id);
        $this->assertStringContainsString('/find/121361?', $this->transport->url());
        $this->assertSame('tvdb_id', $this->transport->query()['external_source']);
        // Nothing is asked for a number that cannot be one.
        $this->assertNull($this->provider()->byTvdbId(TitleKind::Show, 0));
        $this->assertCount(1, $this->transport->sent);
    }

    public function testReadsEveryPageOfAChangeList(): void
    {
        $this->transport->respond(['results' => [['id' => 1, 'adult' => false], ['id' => 2, 'adult' => false]], 'page' => 1, 'total_pages' => 2])
            ->respond(['results' => [['id' => 2, 'adult' => false], ['id' => 3, 'adult' => null]], 'page' => 2, 'total_pages' => 2]);

        $this->assertSame([1, 2, 3], $this->provider()->changedIds(TitleKind::Show, '2026-12-01', '2026-12-04'));
        $this->assertStringContainsString('/tv/changes?', $this->transport->url());
        $this->assertSame(['start_date' => '2026-12-01', 'end_date' => '2026-12-04', 'page' => '2'], $this->transport->query(1));
    }

    public function testReadsTheMoviesACollectionIsMadeOf(): void
    {
        $this->transport->respond(['id' => 2344, 'name' => 'The Matrix Collection', 'overview' => '', 'parts' => [
            ['id' => 603, 'title' => 'The Matrix', 'release_date' => '1999-03-31'],
            ['id' => 999, 'title' => 'The Matrix 5', 'release_date' => ''],
            ['id' => 0.5, 'title' => 'Broken'],
        ]]);

        $parts = $this->provider()->collection(2344)->parts;

        $this->assertSame([[603, 'The Matrix', '1999-03-31'], [999, 'The Matrix 5', null]], array_map(static fn ($p): array => [$p->id, $p->name, $p->releaseDate], $parts));
    }

    public function testReadsASeasonWithItsEpisodes(): void
    {
        $this->transport->respond([
            'id'            => 3624,
            'season_number' => 1,
            'name'          => 'Season 1',
            'air_date'      => '2011-04-17',
            'overview'      => 'Winter.',
            'poster_path'   => '/s1.jpg',
            'episodes'      => [Fixtures::episode(1), Fixtures::episode(2)],
        ]);

        $season = $this->provider()->season(1399, 1);

        $this->assertStringStartsWith('https://api.themoviedb.org/3/tv/1399/season/1?', $this->transport->url());
        $this->assertSame(1399, $season->showId);
        $this->assertSame([1, 2], array_column($season->episodes, 'episodeNumber'));
        $this->assertNull($season->episodes[0]->rating);
        $this->assertSame('2026-12-04T10:00:00+00:00', $season->episodes[1]->fetchedAt->format(DATE_ATOM));
    }

    public function testReadsAnEpisodeWithGuestsAndCrew(): void
    {
        $this->transport->respond(Fixtures::episode(3));

        $episode = $this->provider()->episode(1399, 1, 3);

        $this->assertStringStartsWith('https://api.themoviedb.org/3/tv/1399/season/1/episode/3?', $this->transport->url());
        $this->assertSame(3, $episode->episodeNumber);
        $this->assertSame('/still.jpg', $episode->stillPath);
        $this->assertSame(['Guest', 'Director'], array_column($episode->credits, 'name'));
    }

    public function testUsesTheConfiguredLanguageAndItsRegion(): void
    {
        $this->config->language = 'de-DE';
        $this->transport->respond(Fixtures::movie());

        $movie = $this->provider()->movie(11);

        $this->assertSame('de-DE', $this->transport->query()['language']);
        $this->assertSame('12', $movie->contentRating);
    }

    public function testTheConfiguredRatingCountryComesFirstThenTheUnitedStates(): void
    {
        $this->config->ratingCountry = 'ro';
        $data                        = Fixtures::movie();
        $data['release_dates']['results'][] = ['iso_3166_1' => 'RO', 'release_dates' => [
            ['certification' => '', 'type' => 3],
            ['certification' => 'AP-12', 'type' => 4],
        ]];
        $this->transport->respond($data);

        $movie = $this->provider()->movie(11);

        // The theatrical release has no certification there; another release of the country does.
        $this->assertSame(['AP-12', 'RO'], [$movie->contentRating, $movie->ratingCountry]);

        $this->transport->respond(Fixtures::movie());
        $movie = $this->provider()->movie(11);

        // No rating in Romania: the American theatrical one, not the television one before it.
        $this->assertSame(['PG', 'US'], [$movie->contentRating, $movie->ratingCountry]);
    }

    public function testAShowRatingFallsBackToTheUnitedStates(): void
    {
        $this->config->ratingCountry = 'GB';
        $data                        = Fixtures::show();
        $this->transport->respond($data);

        $show = $this->provider()->show(1399);

        $this->assertSame(['TV-MA', 'US'], [$show->contentRating, $show->ratingCountry]);

        $data['content_ratings']['results'][] = ['iso_3166_1' => 'GB', 'rating' => '18'];
        $this->transport->respond($data);
        $show = $this->provider()->show(1399);

        $this->assertSame(['18', 'GB'], [$show->contentRating, $show->ratingCountry]);
    }

    public function testATitleWithoutAnyRatingHasNone(): void
    {
        $data                             = Fixtures::movie();
        $data['release_dates']['results'] = [['iso_3166_1' => 'US', 'release_dates' => [['certification' => '', 'type' => 3]]]];
        $this->transport->respond($data);

        $movie = $this->provider()->movie(11);

        $this->assertNull($movie->contentRating);
        $this->assertNull($movie->ratingCountry);
    }

    public function testRejectsAMalformedLanguage(): void
    {
        $this->config->language = 'english';

        $this->expectException(InvalidArgumentException::class);

        $this->provider();
    }

    public function testToleratesMissingOptionalData(): void
    {
        $this->transport->respond(['id' => 5, 'title' => 'Bare', 'release_date' => '2020-02-31', 'runtime' => 0, 'poster_path' => '/../evil.jpg']);

        $movie = $this->provider()->movie(5);

        $this->assertNull($movie->releaseDate);
        $this->assertNull($movie->runtimeMs);
        $this->assertNull($movie->posterPath);
        $this->assertNull($movie->contentRating);
        $this->assertSame([], $movie->credits);
    }

    public function testRejectsARecordWithoutIdentity(): void
    {
        $this->transport->respond(['title' => 'No id']);

        $this->expectException(InvalidResponseException::class);

        $this->provider()->movie(5);
    }

    public function testRejectsASearchAnswerWithoutResults(): void
    {
        $this->transport->respond(['page' => 1]);

        $this->expectException(InvalidResponseException::class);

        $this->provider()->searchMovies('Anything');
    }

    public function testBuildsImageDownloadUrls(): void
    {
        $this->assertSame('https://image.tmdb.org/t/p/w500/a_B-1.jpg', $this->provider()->imageUrl('/a_B-1.jpg', ImageKind::Poster));
        $this->assertSame('https://image.tmdb.org/t/p/original/logo.svg', $this->provider()->imageUrl('/logo.svg', ImageKind::Backdrop));
    }

    #[DataProvider('badImagePaths')]
    public function testRefusesUnsafeImagePaths(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->provider()->imageUrl($path, ImageKind::Poster);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function badImagePaths(): iterable
    {
        yield ['https://example.com/a.jpg'];
        yield ['/a/../../b.jpg'];
        yield ['a.jpg'];
        yield ['/a.php'];
        yield ["/a.jpg\n"];
    }
}
