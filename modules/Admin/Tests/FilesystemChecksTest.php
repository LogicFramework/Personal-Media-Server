<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Health\Checks\DirectoriesCheck;
use Modules\Admin\Health\Checks\MediaRootsCheck;
use Modules\Admin\Health\Checks\OpenBasedirCheck;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\Status;
use Modules\Admin\Tests\Support\FakeFileAccess;
use Modules\Admin\Tests\Support\FakePhpRuntime;
use Modules\Admin\Tests\Support\HealthTestCase;
use Modules\Library\Tests\Support\TemporaryDirectory;

/**
 * @internal
 */
final class FilesystemChecksTest extends HealthTestCase
{
    private const WRITABLE = ['/app/writable/cache', '/app/writable/logs', '/app/writable/session', '/app/writable/uploads'];

    public function testWritableDirectoriesPass(): void
    {
        $all = [...self::WRITABLE, '/cache'];

        $results = $this->directories(new FakeFileAccess($all, $all))->run();

        $this->assertCount(5, $results);
        $this->assertSame([Status::Ok], array_values(array_unique($this->statuses($results), SORT_REGULAR)));
    }

    public function testReportsMissingAndReadOnlyDirectories(): void
    {
        $results = $this->directories(new FakeFileAccess(self::WRITABLE, ['/app/writable/cache']))->run();

        $statuses = $this->statuses($results);
        $this->assertSame(Status::Ok, $statuses['writable/cache']);
        $this->assertSame(Status::Failed, $statuses['writable/logs']);
        $this->assertSame(Status::Failed, $statuses[lang('Admin.doctor.directories.cache')]);
    }

    public function testACacheInsideAMediaRootFails(): void
    {
        $all   = [...self::WRITABLE, '/cache'];
        $files = new FakeFileAccess($all, $all, links: ['/cache' => '/media/main/cache']);

        $results = $this->directories($files)->run();

        $this->assertSame(Status::Failed, $this->statuses($results)[lang('Admin.doctor.directories.cache')]);
        $this->assertStringContainsString(lang('Admin.doctor.directories.insideMedia', ['/cache']), $this->text($results));
    }

    public function testWarnsWhenRunAsRootAndRequiresACachePath(): void
    {
        $php         = new FakePhpRuntime();
        $php->userId = 0;

        $results = (new DirectoriesCheck(new FakeFileAccess(self::WRITABLE, self::WRITABLE), $php, '/app/writable/', '', []))->run();

        $statuses = $this->statuses($results);
        $this->assertSame(Status::Warning, $statuses[lang('Admin.doctor.directories.account')]);
        $this->assertSame(Status::Failed, $statuses[lang('Admin.doctor.directories.cache')]);
    }

    public function testAReadableReadOnlyMediaRootPasses(): void
    {
        $files = new FakeFileAccess(['/media/main'], entries: ['/media/main' => ['/media/main/Films']]);

        $results = (new MediaRootsCheck($files, 'main:/media/main/'))->run();

        $this->assertSame([(string) lang('Admin.doctor.media.root', ['main']) => Status::Ok], $this->statuses($results));
    }

    public function testFailsForMissingUnreadableAndWritableMediaRoots(): void
    {
        $files = new FakeFileAccess(
            ['/locked', '/open', '/partly'],
            ['/open', '/partly/Films'],
            ['/locked'],
            ['/partly' => ['/partly/Films']],
        );

        $results = (new MediaRootsCheck($files, 'gone:/gone,locked:/locked,open:/open,partly:/partly'))->run();

        $this->assertSame([Status::Failed], array_values(array_unique($this->statuses($results), SORT_REGULAR)));
        $this->assertCount(4, $results);
        $this->assertStringContainsString(lang('Admin.doctor.media.writable', ['/partly/Films']), $this->text($results));
    }

    public function testFailsWithoutUsableMediaRoots(): void
    {
        $none    = (new MediaRootsCheck(new FakeFileAccess(), ''))->run();
        $invalid = (new MediaRootsCheck(new FakeFileAccess(), 'films:relative/path'))->run();

        $this->assertSame(lang('Admin.doctor.media.none'), $none[0]->detail);
        $this->assertSame(
            [lang('Admin.doctor.media.ignored', ['1']), lang('Admin.doctor.media.none')],
            array_column($invalid, 'detail'),
        );
    }

    public function testWithoutAnOpenBasedirNothingIsBlocked(): void
    {
        $results = $this->basedir(new FakeFileAccess(), new FakePhpRuntime())->run();

        $this->assertSame(['open_basedir' => Status::Ok], $this->statuses($results));
        $this->assertSame(lang('Admin.doctor.basedir.none'), $results[0]->detail);
    }

    public function testAnOpenBasedirOfTheCommandLineThatBlocksMediaFails(): void
    {
        $php              = new FakePhpRuntime();
        $php->openBasedir = '/app/:/cache';

        $results = $this->basedir(new FakeFileAccess(), $php)->run();

        $this->assertSame(Status::Failed, $results[0]->status);
        $this->assertSame(lang('Admin.doctor.basedir.blocks', ['media (/media/main)']), $results[0]->detail);
    }

    public function testReadsTheUserIniFilesOfTheSite(): void
    {
        $files = new FakeFileAccess(contents: [
            '/app/public/.user.ini' => "open_basedir=/app/:/tmp/\n",
            '/app/.user.ini'        => "open_basedir=/app/public/:/tmp/\n",
        ]);

        $results = $this->basedir($files, new FakePhpRuntime())->run();

        $this->assertSame([Status::Failed, Status::Warning], array_column($results, 'status'));
        $this->assertStringContainsString('cache (/cache), media (/media/main)', $results[0]->detail);
        $this->assertStringContainsString('application (/app)', $results[1]->detail);
    }

    public function testAnOpenBasedirThatAllowsEverythingNeededPasses(): void
    {
        // "/srv" is where the configured media path really leads.
        $files = new FakeFileAccess(
            links: ['/media/main' => '/srv/media'],
            contents: ['/app/public/.user.ini' => 'open_basedir="/app/:/cache/:/srv/"'],
        );

        $results = $this->basedir($files, new FakePhpRuntime())->run();

        $this->assertSame([Status::Ok], array_column($results, 'status'));
    }

    public function testLookingAtRealDirectoriesChangesNothing(): void
    {
        $media = new TemporaryDirectory();
        $media->file('Films/A Film (2001).mkv', 'content');
        $before = $media->snapshot();

        try {
            $results = (new MediaRootsCheck(new FileAccess(), 'main:' . $media->path))->run();
            $inside  = (new DirectoriesCheck(new FileAccess(), new FakePhpRuntime(), $media->path, $media->path . '/Films', [$media->path]))->run();

            // The test account owns the directory, so it can write there.
            $this->assertSame(Status::Failed, $results[0]->status);
            $this->assertSame(Status::Failed, $inside[array_key_last($inside)]->status);
            $this->assertSame($before, $media->snapshot());
        } finally {
            $media->remove();
        }
    }

    private function basedir(FakeFileAccess $files, FakePhpRuntime $php): OpenBasedirCheck
    {
        return new OpenBasedirCheck(
            $files,
            $php,
            ['application' => '/app', 'cache' => '/cache', 'media' => '/media/main'],
            '/app/public/.user.ini',
            '/app/.user.ini',
        );
    }

    private function directories(FakeFileAccess $files): DirectoriesCheck
    {
        return new DirectoriesCheck($files, new FakePhpRuntime(), '/app/writable/', '/cache', ['/media/main']);
    }
}
