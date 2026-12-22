<?php

declare(strict_types=1);

namespace Modules\Discovery\Tests;

use CodeIgniter\I18n\Time;
use Modules\Activity\Services\TitleMark;
use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Discovery\Services\Rules\ReasonKind;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;

/**
 * The list of suggestions of a profile: built from what it watched and marked, of titles the
 * account does not have on the server (docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md §8, §9).
 *
 * @internal
 */
final class SuggestionBuilderTest extends BrowseTestCase
{
    private function profile(): int
    {
        return $this->profiles[(int) $this->ana->id]->id;
    }

    /** A record TMDB sent about a title, released and voted on unless said otherwise. */
    private function known(int $tmdbId, array $values = []): void
    {
        $values += ['name' => 'Record ' . $tmdbId, 'date' => '2003-05-15', 'genres' => [28], 'rating' => 7.0, 'votes' => 1000];
        service('metadataRepository')->saveCandidates(
            [new CandidateRecord(TitleKind::Movie, $tmdbId, $values['name'], $values['date'], '/p.jpg', 'About it.', $values['genres'], $values['rating'], $values['votes'], 'en')],
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
    }

    /**
     * A matched movie with a file, which TMDB recommends these records beside.
     *
     * @param list<int> $recommends
     *
     * @return array{id: int, file: int}
     */
    private function matched(string $name, int $tmdbId, array $recommends = [], ?\Modules\Library\Services\Library $library = null): array
    {
        $movie = $this->movie($name, $library);
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => $tmdbId]);

        foreach ($recommends as $position => $record) {
            $this->db->table('title_recommendations')->insert(['title_id' => $movie['id'], 'tmdb_id' => $record, 'position' => $position]);
        }

        return $movie;
    }

    private function watched(int $titleId, ?\CodeIgniter\Shield\Entities\User $account = null): void
    {
        $account ??= $this->ana;
        service('watchProgress')->markWatched($this->actorOf($account), $this->profiles[(int) $account->id]->id, $titleId);
    }

    private function build(): \Modules\Discovery\Services\BuildResult
    {
        return service('suggestionBuilder')->build($this->actorOf($this->ana), $this->profile());
    }

    /** @return list<string> the stored suggestions, as "movie:603" */
    private function stored(): array
    {
        $rows = $this->db->table('suggestions')->where('profile_id', $this->profile())->orderBy('score', 'DESC')->orderBy('tmdb_id')->get()->getResultArray();

        return array_map(static fn (array $row): string => $row['kind'] . ':' . $row['tmdb_id'], $rows);
    }

    /** @return list<string> what the page shows now */
    private function shown(): array
    {
        return array_map(
            static fn (array $item): string => $item['kind'] . ':' . $item['tmdbId'],
            service('suggestions')->page($this->actorOf($this->ana), $this->profile(), null, 1)['items'],
        );
    }

    public function testATitleOnTheServerIsNotSuggested(): void
    {
        $seen = $this->matched('Matrix', 603, [604, 605]);
        $this->matched('Reloaded', 604);
        $this->known(604);
        $this->known(605);
        $this->watched($seen['id']);

        $this->build();

        $this->assertSame(['movie:605'], $this->stored());
    }

    public function testATitleInALibraryTheAccountCannotSeeIsSuggested(): void
    {
        $seen = $this->matched('Matrix', 603, [604]);
        $this->matched('Reloaded', 604, [], $this->bobs);
        $bobs = $this->matched('Bobs Own', 200, [606], $this->bobs);
        $this->known(604);
        $this->known(606);
        $this->watched($seen['id']);
        $this->watched($bobs['id'], $this->bob);

        $this->build();

        $this->assertSame(['movie:604'], $this->stored());
    }

    public function testMarkedAndWantedTitlesNeverReturn(): void
    {
        $seen = $this->matched('Matrix', 603, [604, 605, 607]);
        $this->known(604);
        $this->known(605);
        $this->known(607);
        $this->watched($seen['id']);
        $this->build();
        $this->assertSame(['movie:604', 'movie:605', 'movie:607'], $this->shown());

        // Gone from the page at once, before any build.
        service('tasteMarks')->markTitle($this->profile(), 'movie', 605, TitleMark::Hidden);
        service('tasteMarks')->want($this->profile(), 'movie', 607);
        $this->assertSame(['movie:604'], $this->shown());

        $this->build();
        $this->assertSame(['movie:604'], $this->stored());
    }

    public function testARecordThatExpiredIsLeftOut(): void
    {
        $seen = $this->matched('Matrix', 603, [604, 605]);
        $this->known(604);
        $this->known(605);
        $this->db->query('UPDATE ' . $this->db->prefixTable('tmdb_candidates') . " SET fetched_at = datetime('now', '-176 days') WHERE tmdb_id = 605");
        $this->watched($seen['id']);

        $this->build();

        $this->assertSame(['movie:604'], $this->stored());
    }

    public function testUnreleasedAndFewVotesAreLeftOut(): void
    {
        $seen = $this->matched('Matrix', 603, [604, 605, 606]);
        $this->known(604);
        $this->known(605, ['date' => Time::now('UTC')->addDays(1)->format('Y-m-d')]);
        $this->known(606, ['votes' => 49]);
        $this->watched($seen['id']);

        $this->build();

        $this->assertSame(['movie:604'], $this->stored());
    }

    public function testColdStartUsesTheLibrary(): void
    {
        $this->matched('Matrix', 603, [604]);
        $this->matched('Speed', 1637, [604, 605]);
        $this->known(604);
        $this->known(605);

        $this->build();

        $this->assertSame(['movie:604', 'movie:605'], $this->stored());
    }

    public function testADislikedTitleOffTheServerLowersWhatItRecommends(): void
    {
        $seen = $this->matched('Matrix', 603, [604, 605]);
        $this->known(604);
        $this->known(605);
        $this->known(900);
        $this->db->table('candidate_recommendations')->insert(['kind' => 'movie', 'source_tmdb_id' => 900, 'tmdb_id' => 604, 'position' => 0]);
        $this->watched($seen['id']);
        service('tasteMarks')->markTitle($this->profile(), 'movie', 900, TitleMark::Dislike);

        $this->build();

        $this->assertSame(['movie:605', 'movie:604'], $this->stored());
    }

    public function testAFilmographyOfATopPersonMakesCandidates(): void
    {
        $seen = $this->matched('Matrix', 603);
        $this->actor($seen['id'], 'Keanu Reeves');
        $person = $this->db->table('people')->where('name', 'Keanu Reeves')->get()->getRowArray();
        $this->db->table('people')->where('id', $person['id'])->update([
            'filmography'         => json_encode([['kind' => 'movie', 'id' => 700, 'name' => 'John Wick', 'year' => 2014, 'role' => 'actor', 'character' => 'John', 'poster' => null, 'episodes' => null, 'order' => 0]]),
            'filmography_version' => 2,
            'details_fetched_at'  => Time::now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->known(700);
        $this->watched($seen['id']);
        service('tasteMarks')->markTitle($this->profile(), 'movie', 603, TitleMark::Like);

        $result = $this->build();

        $this->assertSame(['movie:700'], $this->stored());
        $row = $this->db->table('suggestions')->where('tmdb_id', 700)->get()->getRowArray();
        $this->assertSame(ReasonKind::People->value, $row['first_reason']);
        $this->assertSame([], array_filter($result->lookups, static fn (array $l): bool => $l[0] === 'person'));
    }

    public function testMissingLookupsAreReported(): void
    {
        $seen = $this->matched('Matrix', 603);
        $this->actor($seen['id'], 'Keanu Reeves');
        $person = (int) $this->db->table('people')->where('name', 'Keanu Reeves')->get()->getRow()->tmdb_id;
        $this->known(905, ['name' => 'Seen Elsewhere']);
        service('tasteMarks')->markTitle($this->profile(), 'movie', 905, TitleMark::Like);
        service('tasteMarks')->want($this->profile(), 'movie', 906);
        $this->watched($seen['id']);

        $lookups = $this->build()->lookups;

        $this->assertContains(['person', '', $person, null], $lookups);
        $this->assertContains(['candidate', 'movie', 905, null], $lookups);
        $this->assertContains(['candidate', 'movie', 906, null], $lookups);
    }

    public function testHasListOnceBuilt(): void
    {
        $suggestions = service('suggestions');
        $this->assertFalse($suggestions->hasList($this->actorOf($this->ana), $this->profile()));

        $this->build();

        $this->assertTrue($suggestions->hasList($this->actorOf($this->ana), $this->profile()));
    }
}
