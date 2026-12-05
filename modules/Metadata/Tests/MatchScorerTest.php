<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Services\Matching\MatchQuery;
use Modules\Metadata\Services\Matching\MatchResult;
use Modules\Metadata\Services\Matching\MatchScorer;
use Modules\Metadata\Services\Matching\MatchStatus;
use Modules\Metadata\Services\Matching\ReviewReason;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class MatchScorerTest extends CIUnitTestCase
{
    /**
     * @param list<array{0: string, 1: int|null, 2?: string}> $candidates name, year, original name
     */
    #[DataProvider('confidentCases')]
    public function testAppliesAConfidentMatch(string $title, ?int $year, array $candidates, int $expected = 0): void
    {
        $match = $this->evaluate($title, $year, $candidates);

        $this->assertSame(MatchStatus::Matched, $match->status, $match->reason->value ?? '');
        $this->assertSame($expected + 1, $match->accepted()?->id);
    }

    /**
     * @return iterable<string, array{0: string, 1: int|null, 2: list<array{0: string, 1: int|null, 2?: string}>, 3?: int}>
     */
    public static function confidentCases(): iterable
    {
        yield 'exact title and year' => ['Heat', 1995, [['Heat', 1995]]];
        yield 'a single exact title without a year' => ['Heat', null, [['Heat', 1995], ['Heat Wave', 2009]]];
        yield 'release year differs by one' => ['Heat', 1996, [['Heat', 1995]]];
        yield 'the year picks the right remake' => ['Dune', 2021, [['Dune', 1984], ['Dune', 2021]], 1];
        yield 'exact year beats the neighbouring year' => ['Crash', 2004, [['Crash', 2005], ['Crash', 2004]], 1];
        yield 'punctuation, case and accents' => ['amelie', 2001, [['Amélie', 2001]]];
        yield 'ampersand' => ['Fast and Furious', 2009, [['Fast & Furious', 2009]]];
        yield 'apostrophe' => ['Schindlers List', 1993, [["Schindler's List", 1993]]];
        yield 'missing article' => ['Matrix', 1999, [['The Matrix', 1999]]];
        yield 'original title' => ['La Haine', 1995, [['Hate', 1995, 'La Haine']]];
        yield 'one typo in a long title' => ['The Shawshank Redemtion', 1994, [['The Shawshank Redemption', 1994]]];
        yield 'non-Latin title' => ['千と千尋の神隠し', 2001, [['Spirited Away', 2001, '千と千尋の神隠し']]];
        yield 'matching sequel number' => ['Iron Man 2', 2010, [['Iron Man 2', 2010], ['Iron Man 3', 2013]]];
    }

    /**
     * @param list<array{0: string, 1: int|null, 2?: string}> $candidates
     */
    #[DataProvider('doubtfulCases')]
    public function testAsksForReviewWhenInDoubt(string $title, ?int $year, array $candidates, ReviewReason $reason): void
    {
        $match = $this->evaluate($title, $year, $candidates);

        $this->assertSame(MatchStatus::NeedsReview, $match->status);
        $this->assertSame($reason, $match->reason);
        $this->assertNull($match->accepted());
        $this->assertCount(count($candidates), $match->candidates);
    }

    /**
     * @return iterable<string, array{string, int|null, list<array{0: string, 1: int|null, 2?: string}>, ReviewReason}>
     */
    public static function doubtfulCases(): iterable
    {
        yield 'unrelated title' => ['Heat', 1995, [['Casino', 1995]], ReviewReason::TitleMismatch];
        yield 'near miss on a short title' => ['Alien', 1986, [['Aliens', 1986]], ReviewReason::TitleMismatch];
        yield 'wrong sequel number' => ['Iron Man 2', 2013, [['Iron Man 3', 2013]], ReviewReason::TitleMismatch];
        yield 'sequel missing its numeral' => ['Rocky', 1979, [['Rocky II', 1979]], ReviewReason::TitleMismatch];
        yield 'far year' => ['Heat', 1972, [['Heat', 1995]], ReviewReason::YearMismatch];
        yield 'candidate without a date' => ['Heat', 1995, [['Heat', null]], ReviewReason::LowScore];
        yield 'typo and no year' => ['The Shawshank Redemtion', null, [['The Shawshank Redemption', 1994]], ReviewReason::LowScore];
        yield 'typo and year off by one' => ['The Shawshank Redemtion', 1995, [['The Shawshank Redemption', 1994]], ReviewReason::LowScore];
        yield 'two remakes and no year' => ['Dune', null, [['Dune', 1984], ['Dune', 2021]], ReviewReason::Ambiguous];
        yield 'same title and year twice' => ['Twins', 1988, [['Twins', 1988], ['Twins', 1988]], ReviewReason::Ambiguous];
    }

    public function testPopularityOrdersButNeverDecides(): void
    {
        $match = $this->scorer()->evaluate(
            new MatchQuery(TitleKind::Movie, 'Dune'),
            [$this->candidate(1, 'Dune', 1984, popularity: 1.0), $this->candidate(2, 'Dune', 2021, popularity: 900.0)],
        );

        $this->assertSame(2, $match->candidates[0]->result->id);
        $this->assertNull($match->accepted());
    }

    public function testNothingFoundIsItsOwnStatus(): void
    {
        $match = $this->scorer()->evaluate(new MatchQuery(TitleKind::Movie, 'Heat'), []);

        $this->assertSame(MatchStatus::NoCandidates, $match->status);
        $this->assertNull($match->accepted());
    }

    public function testIgnoresResultsOfTheOtherKind(): void
    {
        $match = $this->scorer()->evaluate(new MatchQuery(TitleKind::Show, 'Heat', 1995), [$this->candidate(1, 'Heat', 1995)]);

        $this->assertSame(MatchStatus::NoCandidates, $match->status);
    }

    /**
     * @param list<array{0: string, 1: int|null, 2?: string}> $candidates
     */
    private function evaluate(string $title, ?int $year, array $candidates): MatchResult
    {
        $results = [];

        foreach ($candidates as $i => $candidate) {
            $results[] = $this->candidate($i + 1, $candidate[0], $candidate[1], $candidate[2] ?? null);
        }

        return $this->scorer()->evaluate(new MatchQuery(TitleKind::Movie, $title, $year), $results);
    }

    private function scorer(): MatchScorer
    {
        return new MatchScorer(0.9, 0.1);
    }

    private function candidate(int $id, string $name, ?int $year, ?string $original = null, float $popularity = 1.0): SearchResult
    {
        return new SearchResult(TitleKind::Movie, $id, $name, $original, null, $year, null, $popularity, null, Time::now('UTC'));
    }
}
