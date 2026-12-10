<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use FilesystemIterator;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Scan\ScanStatus;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryFolder;
use Modules\Library\Tests\Support\LibraryTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Nothing is lost when storage misbehaves, and media are never written
 * (LIB-05, LIB-06, LIB-10, T3.3).
 *
 * @internal
 */
final class ScanSafetyTest extends LibraryTestCase
{
    public function testAnUnmountedFolderKeepsAllData(): void
    {
        $library = $this->scannedLibrary();
        $before  = $this->catalog();

        // The disk is gone: the folder does not exist.
        rename($this->root . '/movies', $this->media->path . '/unplugged');
        $this->assertKept($library, $before, 'unavailable');

        // The mount point remains as an empty directory.
        mkdir($this->root . '/movies');
        $this->assertKept($library, $before, 'unexpectedly empty');

        // Only entries that are no videos are left behind.
        $this->file('movies/.keep');
        $this->file('movies/notes.txt');
        $this->assertKept($library, $before, 'unexpectedly empty');

        // The whole media root is gone.
        unlink($this->root . '/movies/.keep');
        unlink($this->root . '/movies/notes.txt');
        rmdir($this->root . '/movies');
        rename($this->root, $this->media->path . '/root-gone');
        $this->assertKept($library, $before, 'unavailable');

        // Everything is back: nothing needs to be read again.
        rename($this->media->path . '/root-gone', $this->root);
        rename($this->media->path . '/unplugged', $this->root . '/movies');
        $summary = $this->scan($library);

        $this->assertSame(ScanStatus::Completed, $summary->status);
        $this->assertSame([], $this->prober->probed);
        $this->assertSame($before, $this->catalog());
    }

    public function testOneUnavailableFolderDoesNotHoldBackTheOthers(): void
    {
        $this->file('second/Other.mkv');
        $library = $this->scannedLibrary();
        $this->libraries->addFolder($library->id, 'main', 'second');
        $this->scan($library);

        rename($this->root . '/movies', $this->media->path . '/unplugged');
        unlink($this->root . '/second/Other.mkv');
        $this->file('second/New.mkv');
        $summary = $this->scan($library);

        $this->assertSame(ScanStatus::Incomplete, $summary->status);
        $rows = $this->rows();
        $this->assertSame(['present', 'present'], [$rows['One.mkv']['status'], $rows['Show/Two.mkv']['status']]);
        $this->assertSame(['missing', 'present'], [$rows['Other.mkv']['status'], $rows['New.mkv']['status']]);
    }

    public function testADisappearedFileIsMarkedMissingAndRestored(): void
    {
        $library = $this->scannedLibrary();
        $id      = (int) $this->rows()['One.mkv']['id'];
        rename($this->root . '/movies/One.mkv', $this->media->path . '/aside.mkv');

        $summary = $this->scan($library);

        $row = $this->rows()['One.mkv'];
        $this->assertSame(['missing', 1], [$row['status'], $summary->missing]);
        $this->assertNotNull($row['missing_since']);
        $this->assertSame([$id], $this->announcedIds('missing'));
        $this->assertSame(3, $this->db->table('media_streams')->where('media_file_id', $id)->countAllResults());

        $this->scan($library);
        $this->assertSame($row['missing_since'], $this->rows()['One.mkv']['missing_since']);
        $this->assertSame([], $this->announced);

        rename($this->media->path . '/aside.mkv', $this->root . '/movies/One.mkv');
        $this->scan($library);

        $this->assertSame(['present', null], [$this->rows()['One.mkv']['status'], $this->rows()['One.mkv']['missing_since']]);
        $this->assertSame([$id], $this->announcedIds('restored'));
        $this->assertSame([], $this->prober->probed);
    }

    public function testAnEmptiedFolderIsOnlyBelievedWhenConfirmed(): void
    {
        $library = $this->scannedLibrary();
        unlink($this->root . '/movies/One.mkv');
        unlink($this->root . '/movies/Show/Two.mkv');

        $this->scan($library);
        $this->assertSame(['present', 'present'], array_column($this->rows(), 'status'));

        $this->scan($library, acceptEmpty: $this->folderIds($library));

        $this->assertSame(['missing', 'missing'], array_column($this->rows(), 'status'));
        $this->assertSame(6, $this->db->table('media_streams')->countAllResults());
    }

    public function testConfirmingEmptinessDoesNotHelpAnUnavailableFolder(): void
    {
        $library = $this->scannedLibrary();
        rename($this->root . '/movies', $this->media->path . '/unplugged');

        $this->scan($library, acceptEmpty: $this->folderIds($library));

        $this->assertSame(['present', 'present'], array_column($this->rows(), 'status'));
    }

    public function testOnlyAnExplicitPurgeRemovesEntries(): void
    {
        $library = $this->scannedLibrary();
        $id      = (int) $this->rows()['One.mkv']['id'];
        unlink($this->root . '/movies/One.mkv');
        $this->scan($library);
        $this->scan($library);
        $this->assertCount(2, $this->rows());

        $this->announced = [];
        $this->assertSame(1, $this->libraries->purgeMissing($library->id));

        $this->assertSame(['Show/Two.mkv'], array_keys($this->rows()));
        $this->assertSame([$id], $this->announcedIds('removed'));
    }

    public function testWhatCannotBeExaminedIsNotDeclaredMissing(): void
    {
        $this->file('elsewhere/disk/Linked.mkv');
        mkdir($this->root . '/movies');
        symlink('../elsewhere/disk', $this->root . '/movies/disk');
        $library = $this->scannedLibrary();
        $this->assertSame('present', $this->rows()['disk/Linked.mkv']['status']);

        // The linked disk is not mounted: the link dangles.
        rename($this->root . '/elsewhere/disk', $this->root . '/elsewhere/away');
        $summary = $this->scan($library);

        $this->assertSame(ScanStatus::Incomplete, $summary->status);
        $this->assertSame('present', $this->rows()['disk/Linked.mkv']['status']);
    }

    public function testDoesNotFollowLinksOutOfTheMediaRootOrInCircles(): void
    {
        $this->media->file('private/secret.mkv', 'outside');
        $library = $this->scannedLibrary();
        symlink($this->media->path . '/private', $this->root . '/movies/outside');
        symlink($this->media->path . '/private/secret.mkv', $this->root . '/movies/secret.mkv');
        symlink($this->root . '/movies', $this->root . '/movies/Show/again');

        $this->scan($library);

        $this->assertSame(['One.mkv', 'Show/Two.mkv'], array_keys($this->rows()));
        $this->assertSame([], $this->prober->probed);
    }

    public function testAFolderReplacedByALinkOutOfTheRootIsUnavailable(): void
    {
        $this->media->file('private/secret.mkv', 'outside');
        $library = $this->scannedLibrary();
        $before  = $this->catalog();
        rename($this->root . '/movies', $this->media->path . '/unplugged');
        symlink($this->media->path . '/private', $this->root . '/movies');

        $this->assertKept($library, $before, 'unavailable');
    }

    public function testAFolderThatDisappearsWhileFilesAreReadDoesNotDamageEntries(): void
    {
        $this->file('movies/One.mkv', 'corrupt');
        $this->file('movies/Two.mkv', 'corrupt');
        $library              = $this->library();
        $this->prober->before = function (): void {
            if (is_dir($this->root . '/movies')) {
                rename($this->root . '/movies', $this->media->path . '/unplugged');
            }
        };

        $this->scan($library);

        $this->assertSame(['present', 'present'], array_column($this->rows(), 'status'));
        $this->assertSame([null, null], array_column($this->rows(), 'last_error'));
        $this->assertSame([], $this->announcedIds('added'));
    }

    public function testScanningWritesNothingUnderTheMediaRoot(): void
    {
        $this->file('movies/Film/Film.mkv', str_repeat('film', 50_000));
        $this->file('movies/Film/Film.en.srt', 'cues');
        $this->file('movies/Film/Subs/Film.fr.srt', 'cues');
        $this->file('movies/broken.mkv', 'corrupt');
        $this->file('movies/empty.mkv', '');
        $library = $this->library();

        $before = $this->untouchedSnapshot();
        $this->scan($library);
        $this->scan($library);
        $this->scan($library, ScanKind::Full);
        $this->libraries->purgeMissing($library->id);
        $this->libraries->delete($library->id, true);

        $this->assertSame($before, $this->snapshot());
    }

    /**
     * No source file of the module can change the file system at all.
     */
    public function testTheModuleContainsNoWritingFileSystemCalls(): void
    {
        $writers = 'file_put_contents|fwrite|fputs|fputcsv|ftruncate|unlink|rmdir|mkdir|rename|copy|touch|chmod|chown'
            . '|chgrp|symlink|link|tempnam|tmpfile|move_uploaded_file|write_file|delete_files';
        $module  = dirname(__DIR__);
        $found   = [];
        $files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = $file->getPathname();

            if ($file->getExtension() !== 'php' || str_contains($path, '/Tests/')) {
                continue;
            }

            $code = php_strip_whitespace($path);
            preg_match_all('/(?<![\w>:$])(?<!function )(' . $writers . ')\s*\(/i', $code, $calls);
            // Any fopen mode other than reading.
            preg_match_all('/fopen\s*\([^;]*?,\s*[\'"](?!r[bt]?[\'"])[a-z+]+[\'"]/i', $code, $opens);

            foreach ([...$calls[1], ...$opens[0]] as $call) {
                $found[] = substr($path, strlen($module) + 1) . ': ' . $call;
            }
        }

        sort($found);

        // The only writes go into the pipe to a child process.
        $this->assertSame(['Process/NativeProcessRunner.php: fwrite'], $found);
    }

    /**
     * Confirming one folder says nothing about another: a second one that is only
     * not mounted looks just as empty and must keep everything.
     */
    public function testConfirmingOneEmptiedFolderKeepsAnUnmountedOne(): void
    {
        $this->file('second/Other.mkv');
        $this->file('second/Deep/More.mkv');
        $library = $this->scannedLibrary();
        $this->libraries->addFolder($library->id, 'main', 'second');
        $this->scan($library);
        $before = $this->catalog();
        [$emptied] = $this->folderIds($library);

        // The first folder is emptied by its owner; the second disk is not mounted,
        // and its mount point stays behind as an empty directory.
        unlink($this->root . '/movies/One.mkv');
        unlink($this->root . '/movies/Show/Two.mkv');
        rename($this->root . '/second', $this->media->path . '/unplugged');
        mkdir($this->root . '/second');

        $summary = $this->scan($library);
        $this->assertSame($before, $this->catalog(), 'Without a confirmation nothing changes.');
        $this->assertSame(ScanStatus::Incomplete, $summary->status);

        $summary = $this->scan($library, acceptEmpty: [$emptied]);

        $rows = $this->rows();
        $this->assertSame(['missing', 'missing'], [$rows['One.mkv']['status'], $rows['Show/Two.mkv']['status']]);
        $this->assertSame(['present', 'present'], [$rows['Other.mkv']['status'], $rows['Deep/More.mkv']['status']]);
        $this->assertSame([null, null], [$rows['Other.mkv']['missing_since'], $rows['Deep/More.mkv']['missing_since']]);
        $this->assertSame(ScanStatus::Incomplete, $summary->status);
        $this->assertStringContainsString('unexpectedly empty, nothing was changed: main:second', (string) $summary->message());
        $this->assertSame(
            [(int) $rows['One.mkv']['id'], (int) $rows['Show/Two.mkv']['id']],
            $this->announcedIds('missing'),
        );
    }

    /** @return list<int> */
    private function folderIds(Library $library): array
    {
        return array_map(static fn (LibraryFolder $folder): int => $folder->id, $this->libraries->folders($library->id));
    }

    private function scannedLibrary(): Library
    {
        $this->file('movies/One.mkv');
        $this->file('movies/Show/Two.mkv');
        $library = $this->library();
        $this->scan($library);

        return $library;
    }

    /**
     * @param array<string, mixed> $before
     */
    private function assertKept(Library $library, array $before, string $reason): void
    {
        $summary = $this->scan($library);

        $this->assertSame(ScanStatus::Incomplete, $summary->status);
        $this->assertStringContainsString($reason, (string) $summary->message());
        $this->assertSame($before, $this->catalog());
        $this->assertSame([], $this->announced);
    }

    /**
     * Sets every modification time in the past, directories included, so that any
     * write, creation or removal shows.
     *
     * @return array<string, string>
     */
    private function untouchedSnapshot(): array
    {
        $paths = array_keys($this->snapshot());
        // Children before their directories.
        rsort($paths);

        foreach ($paths as $path) {
            touch($path, 1_000_000_000);
        }

        return $this->snapshot();
    }

    /**
     * @return array<string, string> Modification time, permissions and content of everything under the root.
     */
    private function snapshot(): array
    {
        clearstatcache();
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        $snapshot = [$this->root => filemtime($this->root) . ':' . fileperms($this->root)];

        foreach ($entries as $entry) {
            $snapshot[$entry->getPathname()] = $entry->getMTime() . ':' . $entry->getPerms()
                . ($entry->isFile() ? ':' . hash_file('sha256', $entry->getPathname()) : '');
        }

        ksort($snapshot);

        return $snapshot;
    }
}
