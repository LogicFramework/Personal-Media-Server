<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use Modules\Library\Services\Library;
use Modules\Library\Tests\Support\LibraryTestCase;

/**
 * Moved and renamed files keep their entry (LIB-07, T3.4). Everything that
 * refers to a file refers to this id.
 *
 * @internal
 */
final class MoveDetectionTest extends LibraryTestCase
{
    public function testARenamedFileKeepsItsEntry(): void
    {
        $library = $this->scanned(['Old Name.mkv' => 'the content', 'Other.mkv' => 'something else']);
        $id      = $this->id('Old Name.mkv');
        $this->db->table('media_files')->where('id', $id)->update(['match_status' => 'manual']);
        $streams = $this->streams($id);

        rename($this->root . '/movies/Old Name.mkv', $this->root . '/movies/New Name.mkv');
        $summary = $this->scan($library);

        $row = $this->rows()['New Name.mkv'];
        $this->assertSame([$id, 'present', 'manual'], [(int) $row['id'], $row['status'], $row['match_status']]);
        $this->assertSame(['title' => 'New Name.mkv'], json_decode($row['parsed'], true));
        $this->assertCount(2, $this->rows());
        $this->assertSame($streams, $this->streams($id));
        $this->assertSame([], $this->prober->probed);
        $this->assertSame(['New Name.mkv'], $this->parser->parsed);
        $this->assertSame([1, 0, 0], [$summary->moved, $summary->added, $summary->missing]);
        $this->assertSame([$id], $this->announcedIds('moved'));
        $this->assertSame([], $this->announcedIds('added'));
    }

    public function testFindsAFileMovedToAnotherFolderOfTheLibrary(): void
    {
        $this->file('more/Keep.mkv');
        $library = $this->scanned(['Film.mkv' => 'the content', 'Stays.mkv' => 'other']);
        $second  = $this->libraries->addFolder($library->id, 'main', 'more');
        $this->scan($library);
        $id = $this->id('Film.mkv');

        mkdir($this->root . '/more/Film (2001)');
        rename($this->root . '/movies/Film.mkv', $this->root . '/more/Film (2001)/Film.mkv');
        $this->scan($library);

        $row = $this->rows()['Film (2001)/Film.mkv'];
        $this->assertSame([$id, $second->id], [(int) $row['id'], (int) $row['library_folder_id']]);
    }

    public function testFindsAFileThatReappearsElsewhereLater(): void
    {
        $library = $this->scanned(['Film.mkv' => 'the content', 'Stays.mkv' => 'other']);
        $id      = $this->id('Film.mkv');
        rename($this->root . '/movies/Film.mkv', $this->media->path . '/aside.mkv');
        $this->scan($library);
        $this->assertSame('missing', $this->rows()['Film.mkv']['status']);

        rename($this->media->path . '/aside.mkv', $this->root . '/movies/Back.mkv');
        $this->scan($library);

        $row = $this->rows()['Back.mkv'];
        $this->assertSame([$id, 'present', null], [(int) $row['id'], $row['status'], $row['missing_since']]);
    }

    public function testACopyIsANewFile(): void
    {
        $library = $this->scanned(['Film.mkv' => 'the content']);
        $this->file('movies/Copy.mkv', 'the content');

        $summary = $this->scan($library);

        $this->assertSame([0, 1], [$summary->moved, $summary->added]);
        $this->assertSame(['present', 'present'], array_column($this->rows(), 'status'));
    }

    public function testIdenticalFilesAreToldApartByName(): void
    {
        $library = $this->scanned(['x/a.mkv' => 'same', 'x/b.mkv' => 'same']);
        [$a, $b] = [$this->id('x/a.mkv'), $this->id('x/b.mkv')];

        rename($this->root . '/movies/x', $this->root . '/movies/y');
        $this->scan($library);

        $this->assertSame([$a, $b], [$this->id('y/a.mkv'), $this->id('y/b.mkv')]);
        $this->assertCount(2, $this->rows());
    }

    public function testDoesNotGuessBetweenIdenticalFiles(): void
    {
        $library = $this->scanned(['a.mkv' => 'same', 'b.mkv' => 'same']);

        rename($this->root . '/movies/a.mkv', $this->root . '/movies/c.mkv');
        rename($this->root . '/movies/b.mkv', $this->root . '/movies/d.mkv');
        $summary = $this->scan($library);

        $this->assertSame([0, 2, 2], [$summary->moved, $summary->added, $summary->missing]);
    }

    public function testDifferentContentOfTheSameSizeIsNotAMove(): void
    {
        $library = $this->scanned(['a.mkv' => 'AAAA', 'keep.mkv' => 'x']);
        unlink($this->root . '/movies/a.mkv');
        $this->file('movies/b.mkv', 'BBBB');

        $summary = $this->scan($library);

        $this->assertSame([0, 1, 1], [$summary->moved, $summary->added, $summary->missing]);
    }

    public function testEmptyFilesAreNeverPaired(): void
    {
        $library = $this->scanned(['a.mkv' => '', 'keep.mkv' => 'x']);
        rename($this->root . '/movies/a.mkv', $this->root . '/movies/b.mkv');

        $this->assertSame(0, $this->scan($library)->moved);
    }

    public function testTheFingerprintCoversTheEndOfLargeFiles(): void
    {
        $head    = str_repeat('h', 200_000);
        $library = $this->scanned(['a.mkv' => $head . 'end one', 'keep.mkv' => 'x']);
        unlink($this->root . '/movies/a.mkv');
        $this->file('movies/b.mkv', $head . 'end two');

        $this->assertSame(0, $this->scan($library)->moved);
    }

    /**
     * @param array<string, string> $files Content by path below the library folder.
     */
    private function scanned(array $files): Library
    {
        foreach ($files as $path => $content) {
            $this->file('movies/' . $path, $content);
        }

        $library = $this->library();
        $this->scan($library);

        return $library;
    }

    private function id(string $path): int
    {
        return (int) $this->rows()[$path]['id'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function streams(int $fileId): array
    {
        return $this->db->table('media_streams')->where('media_file_id', $fileId)->orderBy('id')->get()->getResultArray();
    }
}
