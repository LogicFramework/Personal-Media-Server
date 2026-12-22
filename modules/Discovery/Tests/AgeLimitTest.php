<?php

declare(strict_types=1);

namespace Modules\Discovery\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Modules\Activity\Services\TitleMark;
use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Jobs\FetchCandidateJob;
use Modules\Metadata\Tests\Support\FakeTmdb;

/**
 * Discover for a member with a highest age rating (PRO-05): only titles whose rating TMDB was
 * asked for and the limit allows, on every page, button and cover.
 *
 * @internal
 */
final class AgeLimitTest extends BrowseTestCase
{
    private const FAMILY  = 604;
    private const ADULT   = 605;
    private const UNRATED = 606;
    private const UNKNOWN = 607;

    protected function setUp(): void
    {
        parent::setUp();

        // Sets a token and answers in place of TMDB until tearDown().
        new FakeTmdb($this->media->path . '/cache');

        $movie = $this->movie('The Matrix');
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => 603, 'content_rating' => 'PG', 'rating_age' => 10]);

        foreach ([self::FAMILY, self::ADULT, self::UNRATED, self::UNKNOWN] as $position => $id) {
            $this->db->table('title_recommendations')->insert(['title_id' => $movie['id'], 'tmdb_id' => $id, 'position' => $position]);
        }

        $this->rated(self::FAMILY, 'Family Record', 'PG');
        $this->rated(self::ADULT, 'Adult Record', 'R');
        $this->rated(self::UNRATED, 'Unrated Record', null);
        service('metadataRepository')->saveCandidates([$this->record(self::UNKNOWN, 'Unknown Record')], $this->now());
        service('watchProgress')->markWatched($this->actorOf($this->ana), $this->profile(), $movie['id']);
        $this->db->table('jobs')->truncate();
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();

        parent::tearDown();
    }

    private function profile(): int
    {
        return $this->profiles[(int) $this->ana->id]->id;
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function record(int $tmdbId, string $name): CandidateRecord
    {
        return new CandidateRecord(TitleKind::Movie, $tmdbId, $name, '2003-05-15', '/p' . $tmdbId . '.jpg', 'About it.', [28], 7.1, 12694, 'en');
    }

    /** A record TMDB was asked for: its rating is known, even when there is none. */
    private function rated(int $tmdbId, string $name, ?string $label): void
    {
        service('metadataRepository')->saveFullCandidate($this->record($tmdbId, $name), null, [], $this->now(), $label, $label === null ? null : 'US');
    }

    private function limit(?int $age, bool $unrated = false): void
    {
        $this->db->table('account_access')->where('user_id', (int) $this->ana->id)->update(['max_age' => $age, 'allow_unrated' => $unrated ? 1 : 0]);
        $this->freshServices();
    }

    private function build(): ?int
    {
        return service('suggestionRuns')->run($this->profile());
    }

    /** @return list<int> */
    private function shown(): array
    {
        $ids = array_column(service('suggestions')->page($this->actorOf($this->ana), $this->profile(), null, 1)['items'], 'tmdbId');
        sort($ids);

        return $ids;
    }

    /** @return list<string> */
    private function lookups(): array
    {
        return array_column($this->db->table('jobs')->where('type', FetchCandidateJob::TYPE)->orderBy('id')->get()->getResultArray(), 'payload');
    }

    private function mark(int $tmdbId, string $action): int
    {
        try {
            return $this->submit('suggestions/mark', ['kind' => 'movie', 'tmdb_id' => (string) $tmdbId, 'action' => $action, 'from' => '/suggestions'])->response()->getStatusCode();
        } catch (PageNotFoundException) {
            return 404;
        }
    }

    public function testOnlyAllowedRatingsAreSuggested(): void
    {
        $this->limit(12);

        $this->build();

        $this->assertSame([self::FAMILY], $this->shown());
    }

    public function testUnratedTitlesFollowTheMembersSetting(): void
    {
        $this->limit(12, unrated: true);

        $this->build();

        // One TMDB was not asked about is not "unrated": it stays out.
        $this->assertSame([self::FAMILY, self::UNRATED], $this->shown());
    }

    public function testRatingsNotKnownYetAreLookedUp(): void
    {
        $this->limit(12);

        $this->assertNotNull($this->build(), 'It builds again with what the lookups bring.');
        $this->assertSame(['{"kind":"movie","tmdb_id":607}'], $this->lookups());

        $this->rated(self::UNKNOWN, 'Unknown Record', 'G');
        $this->build();
        $this->assertSame([self::FAMILY, self::UNKNOWN], $this->shown());
    }

    public function testWithoutALimitEverythingIsShownAndNoRatingLookedUp(): void
    {
        $this->build();

        $this->assertSame([self::FAMILY, self::ADULT, self::UNRATED, self::UNKNOWN], $this->shown());
        $this->assertSame([], $this->lookups());
    }

    /** No more ratings are asked for than the list can hold. */
    public function testLookupsStopWhenTheListWouldBeFull(): void
    {
        $this->limit(12);
        config(\Modules\Discovery\Config\Discovery::class)->perKind = 1;

        try {
            $this->build();
        } finally {
            config(\Modules\Discovery\Config\Discovery::class)->perKind = 200;
        }

        $this->assertSame([self::FAMILY], $this->shown());
        $this->assertSame([], $this->lookups());
    }

    public function testANewLimitHidesTheOldListAtOnceAndBuildsAnother(): void
    {
        $this->build();
        $this->watchAs($this->ana);
        $this->assertStringContainsString('Adult Record', $this->page('suggestions'));

        $this->limit(12);

        $page = $this->page('suggestions');
        $this->assertStringNotContainsString('Adult Record', $page);
        $this->assertStringContainsString(esc(lang('Discovery.preparing')), $page);
        $this->assertSame(1, $this->db->table('jobs')->where('type', 'build_suggestions')->countAllResults());
        $this->assertSame([self::FAMILY], $this->shown(), 'The old list itself is filtered too.');
    }

    public function testThePagesFollowTheLimit(): void
    {
        $this->limit(12);
        $this->build();
        $this->watchAs($this->ana);

        $page = $this->page('suggestions');
        $home = $this->page('/');

        $this->assertStringContainsString('Family Record', $page);
        $this->assertStringContainsString('/suggestions#s-movie-604', $home);

        foreach (['Adult Record', 'Unrated Record', 'Unknown Record'] as $name) {
            $this->assertStringNotContainsString($name, $page);
            $this->assertStringNotContainsString($name, $home);
        }

        $this->assertMatchesRegularExpression('#href="(?:/|&\#x2F;)suggestions"#', $this->page('history'));
    }

    /** What was marked before the limit came. */
    public function testMarksWantedTitlesAndCoversFollowTheLimit(): void
    {
        service('tasteMarks')->want($this->profile(), 'movie', self::ADULT);
        service('tasteMarks')->markTitle($this->profile(), 'movie', self::UNKNOWN, TitleMark::Hidden);
        service('tasteMarks')->want($this->profile(), 'movie', self::FAMILY);
        $this->limit(12);
        $this->build();
        $this->watchAs($this->ana);

        $wanted = $this->page('suggestions/wanted');
        $this->assertStringContainsString('Family Record', $wanted);
        $this->assertStringNotContainsString('Adult Record', $wanted);
        $this->assertStringNotContainsString('Unknown Record', $this->page('suggestions/hidden'));
        $this->assertStringContainsString(esc(lang('Discovery.links.wanted', [1])), $this->page('suggestions'));

        $this->assertNotFound('suggestions/cover/movie/605/p605.jpg');
        $this->assertSame(404, $this->mark(self::ADULT, 'unwant'));
        $this->assertNotSame(404, $this->mark(self::FAMILY, 'unwant'));
    }

    public function testATitleAboveTheLimitIsNeverNamedAsTheReason(): void
    {
        // Liked before the limit; TMDB recommends the family record beside it as well.
        service('metadataRepository')->saveFullCandidate($this->record(800, 'Liked Adult'), null, [self::FAMILY], $this->now(), 'R', 'US');
        service('tasteMarks')->markTitle($this->profile(), 'movie', 800, TitleMark::Like);
        $this->build();
        $this->watchAs($this->ana);
        $this->assertStringContainsString('Liked Adult', $this->page('suggestions'));

        $this->limit(12);
        $this->build();

        $page = $this->page('suggestions');
        $this->assertStringContainsString('Family Record', $page);
        $this->assertStringNotContainsString('Liked Adult', $page);
    }

    /** The administrator's correction of a title in a library the member does not see counts too. */
    public function testARatingCorrectedOnTheServerCounts(): void
    {
        $bobs = $this->movie('Family Record', $this->bobs);
        $this->describe($bobs['id'], ['metadata_status' => 'matched', 'tmdb_id' => self::FAMILY, 'content_rating' => '18', 'rating_age' => 18]);
        $this->limit(12);

        $this->build();

        $this->assertSame([], $this->shown());
    }

    public function testWithNothingAllowedYetThePageSaysTitlesAreBeingChecked(): void
    {
        $this->limit(0);
        $this->build();
        $this->watchAs($this->ana);

        $this->assertStringContainsString(esc(lang('Discovery.checking')), $this->page('suggestions'));
    }
}
