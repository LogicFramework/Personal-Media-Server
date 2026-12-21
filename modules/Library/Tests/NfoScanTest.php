<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use Modules\Library\Scan\ScanStatus;
use Modules\Library\Tests\Support\LibraryTestCase;

/**
 * NFO files are found next to videos, read once and again only when they change, and
 * never written (REC-08, rule 1).
 *
 * @internal
 */
final class NfoScanTest extends LibraryTestCase
{
    private const MATRIX = '<movie><title>The Matrix</title><year>1999</year><uniqueid type="tmdb" default="true">603</uniqueid></movie>';

    public function testFindsTheNfoOfEachVideoWithoutWritingAnything(): void
    {
        $this->file('movies/Matrix/The.Matrix.1999.mkv');
        $this->file('movies/Matrix/The.Matrix.1999.nfo', self::MATRIX);
        $this->file('movies/Heat/Heat.mkv');
        $this->file('movies/Heat/movie.nfo', '<movie><title>Heat</title><year>1995</year></movie>');
        $this->file('movies/Alien.mkv');
        $this->file('movies/Unused/readme.nfo', 'Ripped by somebody');
        $this->file('movies/Broken/Broken.mkv');
        $this->file('movies/Broken/Broken.nfo', '<movie><title>Broken</movie');
        $before = $this->media->snapshot();

        $summary = $this->scan($this->library());

        $this->assertSame(ScanStatus::Completed, $summary->status);
        $this->assertSame(0, $summary->errors);
        $this->assertSame($before, $this->media->snapshot());

        $nfo = $this->nfoRows();
        $this->assertSame(['Broken/Broken.nfo', 'Heat/movie.nfo', 'Matrix/The.Matrix.1999.nfo'], array_keys($nfo));
        $this->assertSame(['movie', 603, 'The Matrix', 1999], [$nfo['Matrix/The.Matrix.1999.nfo']['kind'], (int) $nfo['Matrix/The.Matrix.1999.nfo']['tmdb_id'], $nfo['Matrix/The.Matrix.1999.nfo']['title'], (int) $nfo['Matrix/The.Matrix.1999.nfo']['year']]);
        // Unreadable: remembered with the reason, so that it is not read on every scan.
        $this->assertSame([null, 'not_nfo'], [$nfo['Broken/Broken.nfo']['kind'], $nfo['Broken/Broken.nfo']['problem']]);

        $this->assertSame([
            'Broken/Broken.mkv'               => ['Broken/Broken.nfo', null],
            'Heat/Heat.mkv'                   => ['Heat/movie.nfo', null],
            'Matrix/The.Matrix.1999.mkv'      => ['Matrix/The.Matrix.1999.nfo', null],
        ], $this->uses());
    }

    public function testEpisodesFindTheirShowNfoInAFolderAbove(): void
    {
        $library = $this->library('tv', 'Shows');
        $this->file('tv/Breaking Bad/tvshow.nfo', '<tvshow><title>Breaking Bad</title><uniqueid type="tvdb">81189</uniqueid></tvshow>');
        $this->file('tv/Breaking Bad/Season 1/S01E01.mkv');
        $this->file('tv/Breaking Bad/Season 1/S01E01.nfo', '<episodedetails><season>1</season><episode>1</episode></episodedetails>');
        $this->file('tv/Breaking Bad/Season 1/S01E02.mkv');
        $this->file('tv/Other/S01E01.mkv');

        $this->scan($library);

        $this->assertSame([
            'Breaking Bad/Season 1/S01E01.mkv' => ['Breaking Bad/Season 1/S01E01.nfo', 'Breaking Bad/tvshow.nfo'],
            'Breaking Bad/Season 1/S01E02.mkv' => [null, 'Breaking Bad/tvshow.nfo'],
        ], $this->uses());
    }

    public function testOnlyChangedNfoFilesAreReadAgainAndTheirVideosRecognizedAgain(): void
    {
        $library = $this->library();
        $this->file('movies/Matrix.mkv');
        $this->file('movies/Matrix.nfo', self::MATRIX);
        $this->file('movies/Heat.mkv');
        $this->file('movies/Heat.nfo', '<movie><title>Heat</title></movie>');
        $this->scan($library);
        $this->db->table('media_files')->update(['match_status' => 'matched']);
        $read = $this->nfoRows();

        // Nothing changed: nothing is read, nothing goes back to the catalog.
        $this->scan($library);
        $this->assertSame($read, $this->nfoRows());
        $this->assertSame([], $this->announcedIds('changed'));
        $this->assertSame(['matched', 'matched'], array_column($this->rows(), 'match_status'));

        // One NFO is rewritten: only it is read, and only its video is recognized again.
        $this->file('movies/Matrix.nfo', str_replace('603', '604', self::MATRIX), 10);
        $this->scan($library);

        $now = $this->nfoRows();
        $this->assertSame(604, (int) $now['Matrix.nfo']['tmdb_id']);
        $this->assertNotSame($read['Matrix.nfo']['modified_epoch'], $now['Matrix.nfo']['modified_epoch']);
        $this->assertSame($read['Heat.nfo'], $now['Heat.nfo']);
        $this->assertSame([(int) $this->rows()['Matrix.mkv']['id']], $this->announcedIds('changed'));
        $this->assertSame(['matched', 'pending'], [$this->rows()['Heat.mkv']['match_status'], $this->rows()['Matrix.mkv']['match_status']]);
        // Video files are not read again for it.
        $this->assertSame([], $this->prober->probed);
    }

    public function testARemovedNfoIsForgottenAndANewOneFound(): void
    {
        $library = $this->library();
        $this->file('movies/Matrix.mkv');
        $this->file('movies/Matrix.nfo', self::MATRIX);
        $this->file('movies/Heat.mkv');
        $this->scan($library);
        $this->db->table('media_files')->update(['match_status' => 'matched']);

        unlink($this->root . '/movies/Matrix.nfo');
        $this->file('movies/Heat.nfo', '<movie><title>Heat</title></movie>');
        $this->scan($library);

        $this->assertSame(['Heat.nfo'], array_keys($this->nfoRows()));
        $this->assertSame(['Heat.mkv' => ['Heat.nfo', null]], $this->uses());
        $this->assertSame(['pending', 'pending'], array_column($this->rows(), 'match_status'));
    }

    public function testADecisionOfAPersonIsNotHandedBack(): void
    {
        $library = $this->library();
        $this->file('movies/Matrix.mkv');
        $this->scan($library);
        $this->db->table('media_files')->update(['match_status' => 'manual']);

        $this->file('movies/Matrix.nfo', self::MATRIX);
        $this->scan($library);

        $this->assertSame(['Matrix.mkv' => ['Matrix.nfo', null]], $this->uses());
        $this->assertSame('manual', $this->rows()['Matrix.mkv']['match_status']);
        $this->assertSame([], $this->announcedIds('changed'));
    }

    public function testAnOversizedNfoIsNotRead(): void
    {
        $this->file('movies/Big.mkv');
        $this->file('movies/Big.nfo', '<movie><title>Big</title><plot>' . str_repeat('x', 1_100_000) . '</plot></movie>');

        $this->scan($this->library());

        $this->assertSame([null, 'too_large', null], [$this->nfoRows()['Big.nfo']['kind'], $this->nfoRows()['Big.nfo']['problem'], $this->nfoRows()['Big.nfo']['plot']]);
    }

    public function testAFolderThatCannotBeExaminedKeepsWhatWasRead(): void
    {
        $library = $this->library();
        $this->file('movies/Matrix.mkv');
        $this->file('movies/Matrix.nfo', self::MATRIX);
        $this->scan($library);
        $before = [$this->nfoRows(), $this->uses()];

        // The disk is gone; the mount point is empty.
        rename($this->root . '/movies', $this->media->path . '/unplugged');
        mkdir($this->root . '/movies');
        $this->assertSame(ScanStatus::Incomplete, $this->scan($library)->status);

        $this->assertSame($before, [$this->nfoRows(), $this->uses()]);
    }

    public function testTurnedOffNothingIsReadAndWhatWasReadIsForgotten(): void
    {
        $library = $this->library();
        $this->file('movies/Matrix.mkv');
        $this->file('movies/Matrix.nfo', self::MATRIX);
        $this->scan($library);
        $this->db->table('media_files')->update(['match_status' => 'matched']);

        $this->readNfo = false;
        $this->scan($library);

        $this->assertSame([], $this->nfoRows());
        $this->assertSame([], $this->uses());
        // Recognized by its name alone again.
        $this->assertSame('pending', $this->rows()['Matrix.mkv']['match_status']);

        // A new library never reads one.
        $other = $this->library('more', 'More');
        $this->file('more/Heat.mkv');
        $this->file('more/Heat.nfo', '<movie><title>Heat</title></movie>');
        $this->scan($other);
        $this->assertSame([], $this->nfoRows());
    }

    /**
     * @return array<string, array<string, mixed>> media_nfo rows by relative path
     */
    private function nfoRows(): array
    {
        $rows = $this->db->table('media_nfo')->orderBy('relative_path')->get()->getResultArray();

        foreach ($rows as &$row) {
            unset($row['read_at']);
        }

        return array_column($rows, null, 'relative_path');
    }

    /**
     * @return array<string, array{?string, ?string}> the NFO and show NFO of each video that uses one
     */
    private function uses(): array
    {
        $rows = $this->db->query(
            'SELECT f.relative_path, n.relative_path AS own, s.relative_path AS show
             FROM media_file_nfo AS l
             JOIN media_files AS f ON f.id = l.media_file_id
             LEFT JOIN media_nfo AS n ON n.id = l.nfo_id
             LEFT JOIN media_nfo AS s ON s.id = l.show_nfo_id
             ORDER BY f.relative_path',
        )->getResultArray();
        $uses = [];

        foreach ($rows as $row) {
            $uses[$row['relative_path']] = [$row['own'], $row['show']];
        }

        return $uses;
    }
}
