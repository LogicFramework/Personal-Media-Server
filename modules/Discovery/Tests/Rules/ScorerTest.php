<?php

declare(strict_types=1);

namespace Modules\Discovery\Tests\Rules;

use Modules\Discovery\Config\Discovery;
use Modules\Discovery\Services\Rules\CandidateInput;
use Modules\Discovery\Services\Rules\PersonCredit;
use Modules\Discovery\Services\Rules\ReasonKind;
use Modules\Discovery\Services\Rules\Scorer;
use Modules\Discovery\Services\Rules\Signal;
use Modules\Discovery\Services\Rules\Suggestion;
use Modules\Discovery\Services\Rules\TasteBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The score of a suggestion and its reasons (docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md §8).
 *
 * @internal
 */
final class ScorerTest extends TestCase
{
    /**
     * @param list<Signal>         $signals
     * @param list<CandidateInput> $candidates
     * @param array<int, string>   $personMarks
     * @param array<int, true>     $collections
     *
     * @return array<int, Suggestion> by TMDB id
     */
    private function score(array $signals, array $candidates, array $personMarks = [], array $collections = []): array
    {
        $config = new Discovery();
        $counts = [];

        foreach ($candidates as $candidate) {
            foreach ($candidate->genreIds as $genre) {
                $counts[$genre] = ($counts[$genre] ?? 0) + 1;
            }
        }

        $taste  = (new TasteBuilder($config))->build($signals, $personMarks, count($candidates), $counts);
        $scored = (new Scorer($config))->score($taste, $signals, $candidates, $collections);

        return array_column($scored, null, 'tmdbId');
    }

    private static function candidate(int $id, array $people = [], array $genres = [28], ?float $rating = 7.5, ?int $votes = 1000, ?int $collection = null): CandidateInput
    {
        return new CandidateInput('movie', $id, $genres, array_map(static fn (int $p): PersonCredit => new PersonCredit($p, 'actor', 0, null), $people), $rating, $votes, $collection);
    }

    public function testTheOwnersExample(): void
    {
        // A, B and C were watched today; actors 1 and 2 lead all three.
        $both    = [new PersonCredit(1, 'actor', 0, null), new PersonCredit(2, 'actor', 1, null)];
        $signals = [
            new Signal('movie', 101, 1.0, [28], $both, []),
            new Signal('movie', 102, 1.0, [28], $both, []),
            new Signal('movie', 103, 1.0, [28], $both, []),
        ];

        $found = $this->score($signals, [self::candidate(201, [1]), self::candidate(202, [2]), self::candidate(203)]);

        $this->assertGreaterThan($found[203]->score, $found[201]->score);
        $this->assertGreaterThan($found[203]->score, $found[202]->score);
        $this->assertSame(ReasonKind::People, $found[201]->first);
        $this->assertSame([1], $found[201]->reasons['people']);
        $this->assertSame([2], $found[202]->reasons['people']);
    }

    public function testADislikeLowersWhatItRecommends(): void
    {
        $signals = [
            new Signal('movie', 101, 3.0, [], [], [301, 302]),
            new Signal('movie', 102, -3.0, [], [], [301]),
        ];

        $found = $this->score($signals, [self::candidate(301), self::candidate(302)]);

        $this->assertLessThan($found[302]->score, $found[301]->score);
        $this->assertSame(ReasonKind::Similar, $found[302]->first);
        $this->assertSame(['movie:101'], $found[302]->reasons['signals']);
    }

    public function testATitleThatOnlyFillsAColdStartIsNoReason(): void
    {
        // A library title the profile never watched: it counts a little, and explains nothing.
        $signals = [new Signal('movie', 101, 0.2, [28], [], [301], explains: false)];

        $found = $this->score($signals, [self::candidate(301), self::candidate(302)]);

        $this->assertGreaterThan($found[302]->score, $found[301]->score);
        $this->assertSame([], $found[301]->reasons['signals']);
        $this->assertNotSame(ReasonKind::Similar, $found[301]->first);
    }

    public function testFewVotesDoNotCarryARating(): void
    {
        $candidates = [self::candidate(401, rating: 9.5, votes: 4), self::candidate(402, rating: 8.0, votes: 20000)];

        for ($id = 403; $id <= 406; $id++) {
            $candidates[] = self::candidate($id, rating: 6.0, votes: 1000);
        }

        $found = $this->score([], $candidates);

        $this->assertGreaterThan($found[401]->parts['Q'], $found[402]->parts['Q']);
    }

    public function testACollectionPartLeadsWithItsCollection(): void
    {
        $found = $this->score([], [self::candidate(501, collection: 77), self::candidate(502, collection: 78)], collections: [77 => true]);

        $this->assertEqualsWithDelta(0.10, $found[501]->parts['bonus'], 1e-9);
        $this->assertSame(ReasonKind::Collection, $found[501]->first);
        $this->assertSame(77, $found[501]->reasons['collection']);
        $this->assertSame(0.0, $found[502]->parts['bonus']);
        $this->assertNull($found[502]->reasons['collection']);
    }

    public function testWithNothingElseTheFirstReasonIsRated(): void
    {
        $found = $this->score([], [self::candidate(601, genres: [], rating: 8.5, votes: 5000)]);

        $this->assertSame(ReasonKind::Rated, $found[601]->first);
        $this->assertGreaterThan(0, $found[601]->score);
    }

    public function testYourGenresLeadWhenNothingStrongerDoes(): void
    {
        $signals = [new Signal('show', 101, 1.0, [18], [], [])];

        $found = $this->score($signals, [self::candidate(701, genres: [18]), self::candidate(702, genres: [35])]);

        $this->assertSame(ReasonKind::Genres, $found[701]->first);
        $this->assertSame([18], $found[701]->reasons['genres']);
        $this->assertGreaterThan($found[702]->score, $found[701]->score);
    }

    public function testScoresStayBetweenZeroAndOne(): void
    {
        $signals = [];

        for ($id = 1; $id <= 5; $id++) {
            $signals[] = new Signal('movie', $id, $id % 2 === 0 ? -3.0 : 3.0, [28, 18], [new PersonCredit($id, 'actor', 0, null)], [801, 802, 803]);
        }

        $found = $this->score($signals, [self::candidate(801, [1, 3, 5], [28, 18], 9.9, 900000, 9), self::candidate(802, [2, 4], [18]), self::candidate(803, [], [], 1.0, 50)], collections: [9 => true]);

        foreach ($found as $suggestion) {
            $this->assertGreaterThanOrEqual(0.0, $suggestion->score);
            $this->assertLessThanOrEqual(1.0, $suggestion->score);
        }

        $this->assertSame([801, 802, 803], array_keys($found), 'Highest first.');
    }
}
