<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Services\Matching\MatchQuery;
use Modules\Metadata\Services\Matching\MatchScorer;
use Modules\Metadata\Services\Matching\MatchStatus;
use Modules\Metadata\Services\Matching\TitleMatcher;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * @internal
 */
final class TitleMatcherTest extends MetadataTestCase
{
    public function testOneSearchIsEnoughForAConfidentMatch(): void
    {
        $this->transport->respond(Fixtures::page(Fixtures::searchMovie(949, 'Heat', '1995-12-15')));

        $match = $this->matcher()->match(new MatchQuery(TitleKind::Movie, 'Heat', 1995));

        $this->assertSame(949, $match->accepted()?->id);
        $this->assertCount(1, $this->transport->sent);
    }

    public function testSearchesAgainWithoutTheYearWhenTheFilterHidesTheTitle(): void
    {
        $this->transport->respond(Fixtures::page())
            ->respond(Fixtures::page(Fixtures::searchMovie(949, 'Heat', '1995-12-15')));

        $match = $this->matcher()->match(new MatchQuery(TitleKind::Movie, 'Heat', 1996));

        $this->assertSame(949, $match->accepted()?->id);
        $this->assertArrayNotHasKey('primary_release_year', $this->transport->query(1));
    }

    public function testMergesBothSearchesWithoutDuplicates(): void
    {
        $other = Fixtures::searchMovie(1, 'Heat and Dust', '1983-01-01');
        $this->transport->respond(Fixtures::page($other))
            ->respond(Fixtures::page($other, Fixtures::searchMovie(949, 'Heat', '1972-01-01')));

        $match = $this->matcher()->match(new MatchQuery(TitleKind::Movie, 'Heat', 1983));

        $this->assertSame(MatchStatus::NeedsReview, $match->status);
        $this->assertCount(2, $match->candidates);
    }

    public function testNothingFound(): void
    {
        $this->transport->respond(Fixtures::page());

        $match = $this->matcher()->match(new MatchQuery(TitleKind::Show, 'Nothing'));

        $this->assertSame(MatchStatus::NoCandidates, $match->status);
    }

    public function testAnOutageIsNotANonMatch(): void
    {
        $this->config->maxAttempts = 1;
        $this->transport->fail();

        $this->expectException(ProviderUnavailableException::class);

        $this->matcher()->match(new MatchQuery(TitleKind::Movie, 'Heat', 1995));
    }

    private function matcher(): TitleMatcher
    {
        return new TitleMatcher($this->provider(), new MatchScorer(0.9, 0.1));
    }
}
