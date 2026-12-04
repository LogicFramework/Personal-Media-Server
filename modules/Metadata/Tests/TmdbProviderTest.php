<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\I18n\Time;
use InvalidArgumentException;
use Modules\Metadata\Data\Credit;
use Modules\Metadata\Data\CreditRole;
use Modules\Metadata\Data\ImageKind;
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

        $this->assertSame('credits,release_dates', $this->transport->query()['append_to_response']);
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

        $this->assertSame('aggregate_credits,content_ratings', $this->transport->query()['append_to_response']);
        $this->assertSame(2011, $show->year);
        $this->assertNull($show->overview);
        $this->assertSame('TV-MA', $show->contentRating);
        $this->assertSame([0, 1], array_column($show->seasons, 'seasonNumber'));
        $this->assertNull($show->seasons[0]->airDate);
        $this->assertSame('Arya / No One', $show->credits[0]->characterName);
        $this->assertSame([CreditRole::Actor, CreditRole::Director, CreditRole::Writer], array_column($show->credits, 'role'));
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
