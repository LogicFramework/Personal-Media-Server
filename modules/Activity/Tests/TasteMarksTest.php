<?php

declare(strict_types=1);

namespace Modules\Activity\Tests;

use CodeIgniter\Events\Events;
use InvalidArgumentException;
use Modules\Activity\Events\TasteChanged;
use Modules\Activity\Services\TasteMarks;
use Modules\Activity\Services\TitleMark;
use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * Likes, dislikes, hidden and wanted titles of a profile, kept by TMDB id (docs/DATABASE.md, Activity).
 *
 * @internal
 */
final class TasteMarksTest extends ActivityTestCase
{
    /** @var list<int> profiles of the announcements heard */
    private array $heard = [];

    private ?\Closure $listener = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->listener = function (TasteChanged $event): void {
            $this->heard[] = $event->profileId;
        };
        Events::on(TasteChanged::EVENT, $this->listener);
    }

    protected function tearDown(): void
    {
        Events::removeListener(TasteChanged::EVENT, $this->listener);

        parent::tearDown();
    }

    private function marks(): TasteMarks
    {
        return service('tasteMarks');
    }

    private function ana(): int
    {
        return $this->profiles[(int) $this->ana->id]->id;
    }

    private function bob(): int
    {
        return $this->profiles[(int) $this->bob->id]->id;
    }

    public function testAMarkReplacesTheEarlierOne(): void
    {
        $this->marks()->markTitle($this->ana(), 'movie', 603, TitleMark::Like);
        $this->marks()->markTitle($this->ana(), 'movie', 603, TitleMark::Dislike);

        $this->assertSame(TitleMark::Dislike, $this->marks()->titleMark($this->ana(), 'movie', 603));
        $this->assertSame(1, $this->db->table('title_marks')->countAllResults());
    }

    public function testNullClearsAMark(): void
    {
        $this->marks()->markTitle($this->ana(), 'show', 1399, TitleMark::Hidden);
        $this->marks()->markTitle($this->ana(), 'show', 1399, null);

        $this->assertNull($this->marks()->titleMark($this->ana(), 'show', 1399));
        $this->assertSame([], $this->marks()->titleMarks($this->ana()));
    }

    public function testMarksAreOfOneProfileOnly(): void
    {
        $this->marks()->markTitle($this->ana(), 'movie', 603, TitleMark::Like);
        $this->marks()->markPerson($this->ana(), 287, TitleMark::Like);
        $this->marks()->want($this->ana(), 'movie', 604);

        $this->assertArrayHasKey('movie:603', $this->marks()->titleMarks($this->ana()));
        $this->assertSame([], $this->marks()->titleMarks($this->bob()));
        $this->assertSame([], $this->marks()->personMarks($this->bob()));
        $this->assertSame([], $this->marks()->wanted($this->bob()));
    }

    public function testMarksSurviveTheTitleAndItsMetadata(): void
    {
        $movie = $this->movie('Matrix');
        $this->db->table('titles')->where('id', $movie['id'])->update(['tmdb_id' => 603, 'metadata_status' => 'matched']);
        $this->marks()->markTitle($this->ana(), 'movie', 603, TitleMark::Like);

        // What TMDB said expires, and the title itself may go with its library.
        $this->db->table('titles')->where('id', $movie['id'])->update(['tmdb_id' => null, 'metadata_status' => 'pending']);
        $this->db->table('titles')->where('id', $movie['id'])->delete();

        $this->assertSame(0, $this->db->table('titles')->where('id', $movie['id'])->countAllResults());
        $this->assertSame(TitleMark::Like, $this->marks()->titleMarks($this->ana())['movie:603']['mark']);
    }

    public function testAPersonCannotBeHidden(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->marks()->markPerson($this->ana(), 287, TitleMark::Hidden);
    }

    public function testOnlyMoviesAndShowsCanBeMarked(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->marks()->markTitle($this->ana(), 'episode', 603, TitleMark::Like);
    }

    public function testEveryChangeAnnouncesTasteChanged(): void
    {
        $this->marks()->markTitle($this->ana(), 'movie', 603, TitleMark::Like);
        $this->marks()->markTitle($this->ana(), 'movie', 603, null);
        $this->marks()->want($this->ana(), 'movie', 604);
        $this->marks()->unwant($this->ana(), 'movie', 604);

        $this->assertSame([$this->ana(), $this->ana(), $this->ana(), $this->ana()], $this->heard);
    }

    public function testATitleBecomingWatchedAnnouncesTasteChanged(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);

        $this->watch($movie['file'], 200_000);
        $this->assertSame([], $this->heard);

        $this->watch($movie['file'], 590_000);
        $this->assertSame([$this->ana()], $this->heard);
    }

    public function testMarkingAsWatchedAnnouncesTasteChanged(): void
    {
        $movie = $this->movie('Birch');

        service('watchProgress')->markWatched($this->actorOf($this->ana), $this->ana(), $movie['id']);
        service('watchProgress')->markWatched($this->actorOf($this->ana), $this->ana(), $movie['id']);

        $this->assertSame([$this->ana()], $this->heard);
    }

    public function testWantedByAllCountsProfiles(): void
    {
        $this->marks()->want($this->ana(), 'movie', 604);
        $this->marks()->want($this->bob(), 'movie', 604);
        $this->marks()->want($this->bob(), 'show', 1399);

        $this->assertSame(
            [['kind' => 'movie', 'tmdbId' => 604, 'profiles' => 2], ['kind' => 'show', 'tmdbId' => 1399, 'profiles' => 1]],
            $this->marks()->wantedByAll(),
        );
        $this->assertSame([['kind' => 'show', 'tmdbId' => 1399], ['kind' => 'movie', 'tmdbId' => 604]], array_map(
            static fn (array $w): array => ['kind' => $w['kind'], 'tmdbId' => $w['tmdbId']],
            $this->marks()->wanted($this->bob()),
        ));
    }
}
