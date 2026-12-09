<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Sources\Artwork\PosterStore;
use Modules\Sources\Tracking\SeriesTracking;
use Modules\Sources\Tracking\ShowLookup;
use Modules\Sources\Tracking\TrackingRepository;
use RuntimeException;

/**
 * A followed show gets its TMDB picture, summary and year, so it is listed like the others.
 *
 * @internal
 */
final class ShowLookupTest extends ActivityTestCase
{
    private string $posterDir;
    private TrackingRepository $repository;
    private int $series;

    protected function setUp(): void
    {
        parent::setUp();

        $this->posterDir      = sys_get_temp_dir() . '/pms-posters-' . bin2hex(random_bytes(4));
        $this->repository = new TrackingRepository($this->db);
        $profile          = $this->profiles[(int) $this->ana->id]->id;
        $this->series     = (new SeriesTracking($this->repository))->follow($profile, null, 'Night Shift');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->posterDir . '/source-posters/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->posterDir . '/source-posters');
        @rmdir($this->posterDir);

        parent::tearDown();
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(2, 3);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function lookup(?array $found, ?\Closure $download = null): ShowLookup
    {
        return new ShowLookup($this->repository, static fn (): ?array => $found, $download ?? fn (): string => $this->png(), new PosterStore($this->posterDir));
    }

    public function testAFoundShowKeepsItsPictureSummaryAndYear(): void
    {
        $this->assertSame([$this->series], $this->repository->unlookedSeries());

        $this->lookup(['id' => 42, 'name' => 'Night Shift', 'year' => 2024, 'overview' => 'A night.', 'poster_url' => 'https://image.example/p.png'])->lookup($this->series);

        $row = $this->repository->find($this->series);
        $this->assertSame(42, (int) $row['tmdb_id']);
        $this->assertSame(2024, (int) $row['year']);
        $this->assertSame('A night.', $row['overview']);
        $this->assertSame("source-posters/{$this->series}.png", $row['poster_name']);
        $this->assertFileExists("{$this->posterDir}/{$row['poster_name']}");
        $this->assertSame([], $this->repository->unlookedSeries());
    }

    public function testAShowTmdbDoesNotKnowIsRememberedAndNotAskedAgain(): void
    {
        $this->lookup(null)->lookup($this->series);

        $this->assertNotNull($this->repository->find($this->series)['tmdb_checked_at']);
        $this->assertNull($this->repository->find($this->series)['poster_name']);
        $this->assertSame([], $this->repository->unlookedSeries());
    }

    public function testAnUnreachableTmdbLeavesTheShowToBeTriedAgain(): void
    {
        (new ShowLookup($this->repository, static function (): never {
            throw new RuntimeException('down');
        }, fn (): string => '', new PosterStore($this->posterDir)))->lookup($this->series);

        $this->assertSame([$this->series], $this->repository->unlookedSeries());
    }

    public function testWhatIsNotAPictureIsNeverKept(): void
    {
        $this->lookup(['id' => 7, 'name' => 'x', 'year' => null, 'overview' => null, 'poster_url' => 'https://image.example/p'], static fn (): string => '<html>not a picture</html>')->lookup($this->series);

        $row = $this->repository->find($this->series);
        $this->assertSame(7, (int) $row['tmdb_id']);
        $this->assertNull($row['poster_name']);
        $this->assertSame([], glob($this->posterDir . '/source-posters/*') ?: []);
    }
}
