<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\LibraryException;
use Modules\Library\Tests\Support\LibraryTestCase;

/**
 * Libraries, folders and media root validation (LIB-01, LIB-02, T3.1).
 *
 * @internal
 */
final class LibraryManagementTest extends LibraryTestCase
{
    public function testCreatesLibrariesWithFolders(): void
    {
        mkdir($this->root . '/tv/Drama', recursive: true);
        $library = $this->libraries->create('  Shows ', LibraryKind::Shows, 60);
        $folder  = $this->libraries->addFolder($library->id, 'main', 'tv/Drama/');

        $this->assertSame(['Shows', LibraryKind::Shows, 60, true], [$library->name, $library->kind, $library->scanIntervalMinutes, $library->enabled]);
        $this->assertSame(['main', 'tv/Drama'], [$folder->rootKey, $folder->relativePath]);
        $this->assertEquals([$folder], $this->libraries->folders($library->id));
    }

    /**
     * @dataProvider provideInvalidLibraries
     */
    public function testRefusesInvalidLibraries(string $name, ?int $interval, string $code): void
    {
        $this->libraries->create('Taken', LibraryKind::Movies);

        $this->assertRefused($code, fn () => $this->libraries->create($name, LibraryKind::Movies, $interval));
    }

    /**
     * @return iterable<string, array{string, int|null, string}>
     */
    public static function provideInvalidLibraries(): iterable
    {
        yield 'empty name' => ['  ', null, 'name'];

        yield 'long name' => [str_repeat('x', 101), null, 'name'];

        yield 'control character' => ["a\nb", null, 'name'];

        yield 'same name in other case' => ['TAKEN', null, 'nameTaken'];

        yield 'interval too short' => ['New', 1, 'interval'];
    }

    /**
     * @dataProvider provideTraversal
     */
    public function testRejectsTraversal(string $path): void
    {
        mkdir($this->root . '/movies');
        mkdir($this->media->path . '/outside');
        $library = $this->libraries->create('Movies', LibraryKind::Movies);

        $this->assertRefused('folder', fn () => $this->libraries->addFolder($library->id, 'main', $path));
        $this->assertSame([], $this->libraries->folders($library->id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTraversal(): iterable
    {
        yield 'parent' => ['..'];

        yield 'sibling of the root' => ['../outside'];

        yield 'through a folder' => ['movies/../../outside'];

        yield 'back inside' => ['movies/../movies'];

        yield 'absolute' => ['/etc'];

        yield 'dot segment' => ['./movies'];

        yield 'empty segment' => ['movies//x'];

        yield 'NUL byte' => ["movies\0"];

        yield 'not there' => ['absent'];
    }

    public function testRejectsASymlinkThatLeavesTheRoot(): void
    {
        $this->media->file('outside/film.mkv');
        mkdir($this->root . '/movies');
        symlink($this->media->path . '/outside', $this->root . '/escape');
        symlink('../../outside', $this->root . '/movies/relative');
        // A name that merely starts like the root's.
        mkdir($this->root . '-other');
        symlink($this->root . '-other', $this->root . '/lookalike');
        $library = $this->libraries->create('Movies', LibraryKind::Movies);

        foreach (['escape', 'movies/relative', 'lookalike'] as $path) {
            $this->assertRefused('folder', fn () => $this->libraries->addFolder($library->id, 'main', $path));
        }
    }

    public function testStoresTheTargetOfASymlinkInsideTheRoot(): void
    {
        mkdir($this->root . '/disk/movies', recursive: true);
        symlink($this->root . '/disk/movies', $this->root . '/link');
        $library = $this->libraries->create('Movies', LibraryKind::Movies);

        $this->assertSame('disk/movies', $this->libraries->addFolder($library->id, 'main', 'link')->relativePath);
        $this->assertRefused('overlap', fn () => $this->libraries->addFolder($library->id, 'main', 'disk/movies'));
    }

    public function testRejectsUnknownRootsAndFiles(): void
    {
        $this->file('film.mkv');
        $library = $this->libraries->create('Movies', LibraryKind::Movies);

        $this->assertRefused('unknownRoot', fn () => $this->libraries->addFolder($library->id, 'other', ''));
        $this->assertRefused('folder', fn () => $this->libraries->addFolder($library->id, 'main', 'film.mkv'));
        $this->assertRefused('unknownLibrary', fn () => $this->libraries->addFolder(999, 'main', ''));
    }

    public function testRejectsOverlappingFolders(): void
    {
        mkdir($this->root . '/a/b/c', recursive: true);
        mkdir($this->root . '/ab');
        $first  = $this->libraries->create('First', LibraryKind::Movies);
        $second = $this->libraries->create('Second', LibraryKind::Movies);
        $this->libraries->addFolder($first->id, 'main', 'a/b');

        foreach (['a/b', 'a', 'a/b/c', ''] as $path) {
            $this->assertRefused('overlap', fn () => $this->libraries->addFolder($second->id, 'main', $path));
        }

        $this->assertSame('ab', $this->libraries->addFolder($second->id, 'main', 'ab')->relativePath);
    }

    public function testKeepsEntriesUnlessTheirDeletionIsAskedFor(): void
    {
        $this->file('movies/film.mkv');
        $library = $this->library();
        $this->scan($library);
        $folder = $this->libraries->folders($library->id)[0];

        $this->assertRefused('folderHasEntries', fn () => $this->libraries->removeFolder($folder->id));
        $this->assertRefused('folderHasEntries', fn () => $this->libraries->delete($library->id));
        $this->assertCount(1, $this->rows());

        $id              = (int) $this->rows()['film.mkv']['id'];
        $this->announced = [];
        $this->libraries->delete($library->id, true);

        $this->assertSame([], $this->rows());
        $this->assertSame([], $this->libraries->all());
        $this->assertSame([$id], $this->announcedIds('removed'));
        $this->assertFileExists($this->root . '/movies/film.mkv');
    }

    public function testAMixedLibraryCanBeCreatedAndALibraryCanBeSwitchedToIt(): void
    {
        mkdir($this->root . '/all');
        mkdir($this->root . '/films');
        $library = $this->libraries->create('Everything', LibraryKind::Mixed);
        $this->libraries->addFolder($library->id, 'main', 'all');
        $this->assertSame(LibraryKind::Mixed, $this->libraries->get($library->id)->kind);

        $movies = $this->libraries->create('Films', LibraryKind::Movies);
        $this->libraries->addFolder($movies->id, 'main', 'films');
        $result = $this->libraries->changeKind($movies->id, LibraryKind::Mixed);

        $this->assertTrue($result->created);
        $this->assertSame(LibraryKind::Mixed, $this->libraries->get($movies->id)->kind);
        $this->assertCount(1, $this->libraries->folders($movies->id));
    }

    private function assertRefused(string $code, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected refusal: ' . $code);
        } catch (LibraryException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }
}
