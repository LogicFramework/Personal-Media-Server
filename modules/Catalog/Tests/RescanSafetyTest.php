<?php

declare(strict_types=1);

namespace Modules\Catalog\Tests;

use Modules\Catalog\Jobs\LinkTitlesJob;
use Modules\Catalog\Jobs\ScheduleLinksJob;
use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Jobs\Config\Jobs;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Services\Library;
use Modules\Library\Services\MatchState;

/**
 * What scans, renames and lost files do to the catalog (LIB-05 to LIB-07, REC-07),
 * and how the work reaches it.
 *
 * @internal
 */
final class RescanSafetyTest extends CatalogTestCase
{
    public function testScanningAgainChangesNothing(): void
    {
        $library = $this->filled();
        $links   = $this->links();

        $this->catalogue($library);
        $this->scan($library, ScanKind::Full);
        $this->runJobs();
        $this->assertSame(0, service('catalogLinker')->linkLibrary($library->id));

        $this->assertSame($links, $this->links());
    }

    public function testLinkingTheSameFilesAgainCreatesNothingNew(): void
    {
        $library = $this->filled();
        $titles  = $this->titles();
        $ids     = array_column($this->links()['titles'], 'id');

        $this->db->table('media_files')->where('id >', 0)->update(['match_status' => 'pending']);
        $this->assertSame(3, service('catalogLinker')->linkLibrary($library->id));

        $this->assertSame($titles, $this->titles());
        $this->assertSame($ids, array_column($this->links()['titles'], 'id'));
    }

    public function testAnEmptiedFolderAndAMissingFileKeepTheCatalog(): void
    {
        $library = $this->filled();
        $links   = $this->links();

        // As an unmounted disk looks.
        rename($this->root . '/movies', $this->root . '/elsewhere');
        mkdir($this->root . '/movies');
        $this->catalogue($library);
        $this->assertSame($links, $this->links());

        rmdir($this->root . '/movies');
        rename($this->root . '/elsewhere', $this->root . '/movies');
        unlink($this->root . '/movies/Northbound (2003).mkv');
        $this->catalogue($library);

        $this->assertSame('missing', $this->rows()['Northbound (2003).mkv']['status']);
        $this->assertSame($links, $this->links());

        $this->file('movies/Northbound (2003).mkv', 'north');
        $this->catalogue($library);
        $this->assertSame($links, $this->links());
    }

    public function testAPurgedFileLeavesItsTitleToReturnTo(): void
    {
        $library = $this->filled();
        $id      = $this->titleId('Northbound');
        unlink($this->root . '/movies/Northbound (2003).mkv');
        $this->catalogue($library);

        $this->libraries->purgeMissing($library->id);
        $this->runJobs();
        $this->assertSame([], $this->titles()['Northbound (2003)']);

        $this->file('movies/Northbound (2003).mkv', 'another copy');
        $this->catalogue($library);

        $this->assertSame($id, $this->titleId('Northbound'));
        $this->assertSame(['Northbound (2003).mkv #1'], $this->titles()['Northbound (2003)']);
    }

    public function testARenamedMovieKeepsItsTitle(): void
    {
        $library = $this->filled();
        $id      = $this->titleId('Northbound');

        mkdir($this->root . '/movies/Northbound (2003)');
        rename($this->root . '/movies/Northbound (2003).mkv', $this->root . '/movies/Northbound (2003)/northbound.mkv');
        $this->catalogue($library);
        $this->assertSame($id, $this->titleId('Northbound'));
        $this->assertSame(['Northbound (2003)/northbound.mkv #1'], $this->titles()['Northbound (2003)']);

        // A corrected name renames the title; it does not leave an empty one behind.
        rename($this->root . '/movies/Northbound (2003)/northbound.mkv', $this->root . '/movies/Southbound (2004).mkv');
        $this->catalogue($library);

        $this->assertSame($id, $this->titleId('Southbound'));
        $this->assertSame(['Southbound (2004).mkv #1'], $this->titles()['Southbound (2004)']);
        $this->assertArrayNotHasKey('Northbound (2003)', $this->titles());
    }

    public function testRenamingOneOfTwoVersionsMovesOnlyThatFile(): void
    {
        $this->file('movies/Ember (2010) 1080p.mkv', 'big');
        $this->file('movies/Ember (2010) 720p.mkv', 'small');
        $library = $this->library();
        $this->catalogue($library);
        $id = $this->titleId('Ember');

        rename($this->root . '/movies/Ember (2010) 720p.mkv', $this->root . '/movies/Cinder (2011) 720p.mkv');
        $this->catalogue($library);

        $this->assertSame($id, $this->titleId('Ember'));
        $this->assertSame([
            'Cinder (2011)' => ['Cinder (2011) 720p.mkv #1 [720p]'],
            'Ember (2010)'  => ['Ember (2010) 1080p.mkv #1 [1080p]'],
        ], $this->titles());
    }

    public function testARenumberedEpisodeMovesToTheOtherEpisode(): void
    {
        $this->file('tv/Ember/Season 1/Ember S01E01.mkv');
        $library = $this->shows();
        $this->catalogue($library);

        rename($this->root . '/tv/Ember/Season 1/Ember S01E01.mkv', $this->root . '/tv/Ember/Season 1/Ember S01E04.mkv');
        $this->catalogue($library);

        $this->assertSame(
            ['Ember (-) S1E1' => [], 'Ember (-) S1E4' => ['Ember/Season 1/Ember S01E04.mkv #1']],
            $this->titles(),
        );
    }

    public function testDecisionsOfAPersonSurviveScansAndRenames(): void
    {
        $library = $this->filled();
        $this->db->table('media_files')->where('relative_path', 'Northbound (2003).mkv')->update(['match_status' => 'manual']);
        $this->db->table('media_files')->where('relative_path', 'Ember (2010).mkv')->update(['match_status' => 'ignored']);
        $links = $this->links();

        rename($this->root . '/movies/Northbound (2003).mkv', $this->root . '/movies/Anything (1990).mkv');
        rename($this->root . '/movies/Ember (2010).mkv', $this->root . '/movies/Other (1991).mkv');
        $this->catalogue($library);
        $this->scan($library, ScanKind::Full);
        $this->runJobs();

        $this->assertSame($links, $this->links());
        $this->assertSame('manual', $this->states()['Anything (1990).mkv']);
        $this->assertSame('ignored', $this->states()['Other (1991).mkv']);
    }

    public function testAFileThatChangedAfterItWasReadIsNotResolved(): void
    {
        $this->file('movies/Northbound (2003).mkv');
        $library = $this->library();
        $this->scan($library);
        $matching = service('fileMatching');
        [$file]   = $matching->pending($library->id, 0, 10);

        $this->db->table('media_files')->where('id', $file->id)->update(['relative_path' => 'Moved.mkv']);

        $this->assertFalse($matching->resolve($file, MatchState::Matched, 1.0));
        $this->assertSame('pending', $this->states()['Moved.mkv']);
    }

    public function testAScanQueuesOneJobAndTheSweepFindsWhatWasMissed(): void
    {
        $this->file('movies/Aspen (2001).mkv');
        $this->file('movies/Birch (2002).mkv');
        $this->file('movies/Cedar (2003).mkv');
        $library = $this->library();

        // Announced in two batches.
        $this->scan($library);
        $this->seeNumRecords(1, 'jobs', ['type' => LinkTitlesJob::TYPE, 'status' => 'queued']);

        // As if the announcement had been lost.
        $this->db->table('jobs')->truncate();
        $this->assertSame(0, $this->db->table('titles')->countAllResults());
        service('jobQueue')->push(ScheduleLinksJob::TYPE);
        $this->runJobs();

        $this->assertSame(3, $this->db->table('titles')->countAllResults());
        $this->assertSame([], service('fileMatching')->librariesWithPending());

        $config = config(Jobs::class);
        $this->assertSame(LinkTitlesJob::class, $config->handlers[LinkTitlesJob::TYPE]);
        $this->assertSame(ScheduleLinksJob::TYPE, $config->schedule['catalog-links']['type']);
    }

    public function testDeletingALibraryDeletesItsTitlesOnly(): void
    {
        $library = $this->filled();
        $this->file('tv/Ember/Season 1/Ember S01E01.mkv');
        $shows = $this->shows();
        $this->catalogue($shows);

        $this->libraries->delete($shows->id, deleteEntries: true);

        $this->assertSame(3, $this->db->table('titles')->countAllResults());
        $this->assertSame(3, $this->db->table('title_files')->countAllResults());
        $this->seeNumRecords(3, 'titles', ['library_id' => $library->id]);
    }

    private function filled(): Library
    {
        $this->file('movies/Northbound (2003).mkv', 'north');
        $this->file('movies/Ember (2010).mkv', 'ember');
        $this->file('movies/Copper Sky (2022).mkv', 'copper');
        $library = $this->library();
        $this->catalogue($library);

        return $library;
    }
}
