<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Services\Card;
use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Library\Services\Actor;

/**
 * The home rows of what the profile has not watched: movies, and the next episode of shows.
 *
 * @internal
 */
final class HomeUnwatchedRowsTest extends BrowseTestCase
{
    public function testMoviesNotStartedHaveARowAndStartedOnesDoNot(): void
    {
        $this->movie('Amber');
        $birch = $this->movie('Birch');
        $this->movie('Cedar');
        $this->movie('Dune', $this->bobs);
        $amber = $this->movie('Elm');
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 590_000);
        $this->watch($birch['file'], 200_000);

        $account = (int) $this->ana->id;
        $cards   = service('homeContent')->unwatchedMovies(new Actor($account, false), $this->profiles[$account]->id);

        // Watched and partly watched ones are elsewhere; what the account may not see is not there.
        $this->assertEqualsCanonicalizing(['Amber', 'Cedar'], array_map(static fn (Card $card): string => $card->name, $cards));

        $page = $this->page('/');
        $this->assertStringContainsString('id="row-unwatched-movies"', $page);
        $this->assertStringContainsString('/movies?state=unwatched', $page);
    }

    public function testEpisodesNotWatchedHaveOneCardPerShowAndLeaveOutWhatContinues(): void
    {
        $going   = $this->show('Going', ['1x1', '1x2']);
        $waiting = $this->show('Waiting', ['1x1', '1x2']);
        $done    = $this->show('Done', ['1x1']);
        $this->watchAs($this->ana);
        // Going is in progress, so "Continue watching" has its next episode; Done has nothing left.
        $this->watch($going['files']['1x1'], 590_000);
        $this->watch($done['files']['1x1'], 590_000);

        $account  = (int) $this->ana->id;
        $actor    = new Actor($account, false);
        $profile  = $this->profiles[$account]->id;
        $home     = service('homeContent');
        $continue = $home->continueRow($actor, $profile);
        $cards    = $home->unwatchedEpisodes($actor, $profile, $continue);

        $this->assertSame(['Waiting'], array_map(static fn (Card $card): string => $card->name, $cards));
        $this->assertSame($waiting['episodes']['1x1'], $cards[0]->id);
        $this->assertSame($waiting['files']['1x1'], $cards[0]->playFileId);
        $this->assertSame("/titles/{$waiting['id']}?season=1#episode-{$waiting['episodes']['1x1']}", $cards[0]->url);

        $page = $this->page('/');
        $this->assertStringContainsString('id="row-unwatched-episodes"', $page);
    }

    public function testNothingToWatchMeansNoRows(): void
    {
        $this->watchAs($this->ana);

        $page = $this->page('/');

        $this->assertStringNotContainsString('row-unwatched-', $page);
    }
}
