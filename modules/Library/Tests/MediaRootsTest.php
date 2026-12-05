<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Support\OpenBasedir;
use Modules\Library\Support\RootProblem;
use Modules\Library\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Media roots that cannot be used, and why.
 *
 * @internal
 */
final class MediaRootsTest extends CIUnitTestCase
{
    private TemporaryDirectory $media;

    protected function setUp(): void
    {
        parent::setUp();

        $this->media = new TemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->media->remove();

        parent::tearDown();
    }

    public function testNamesWhyARootCannotBeUsed(): void
    {
        $file  = $this->media->file('not-a-directory');
        $path  = $this->media->path;
        $roots = new MediaRoots("main:{$path},gone:{$path}/gone,file:{$file}", '');

        $this->assertNull($roots->rootProblem('main'));
        $this->assertSame(RootProblem::Missing, $roots->rootProblem('gone'));
        $this->assertSame(RootProblem::Missing, $roots->rootProblem('file'));
        $this->assertNull($roots->rootProblem('unconfigured'));
    }

    public function testBlamesTheRestrictionWhenARootLiesOutsideIt(): void
    {
        $roots = new MediaRoots('gone:/srv/not-there', '/www/wwwroot/pms/:/tmp/');

        $this->assertSame(RootProblem::Blocked, $roots->rootProblem('gone'));
    }

    public function testEveryProblemHasAMessageInBothLanguages(): void
    {
        foreach (RootProblem::cases() as $problem) {
            foreach (['en', 'ro'] as $locale) {
                $key = 'Library.error.' . $problem->value;
                $this->assertNotSame($key, lang($key, [], $locale));
            }
        }
    }

    #[DataProvider('restrictions')]
    public function testReadsAnOpenBasedirValue(string $setting, string $path, bool $allowed): void
    {
        $this->assertSame($allowed, OpenBasedir::allows($setting, $path));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function restrictions(): iterable
    {
        yield 'no restriction' => ['', '/srv/media', true];
        yield 'the directory itself' => ['/srv/media/', '/srv/media', true];
        yield 'below it' => ['/tmp/:/srv/media', '/srv/media/films', true];
        yield 'everything' => ['/', '/srv/media', true];
        yield 'a sibling sharing the start of the name' => ['/srv/media', '/srv/media-2', false];
        yield 'its parent' => ['/srv/media/films', '/srv/media', false];
        yield 'a relative entry' => ['.', '/srv/media', false];
    }

    /**
     * In a PHP that really is restricted, where looking at a forbidden path
     * raises a warning that CodeIgniter turns into a 500.
     */
    public function testAForbiddenPathRaisesNoWarning(): void
    {
        $this->media->file('allowed/film.mkv', 'video');
        $this->media->file('outside/other.mkv', 'video');
        $allowed = $this->media->path . '/allowed';
        $outside = $this->media->path . '/outside';
        symlink($outside, $allowed . '/outside');
        $modules = dirname(__DIR__, 2);

        $process = proc_open(
            [
                PHP_BINARY,
                '-d', 'open_basedir=' . $modules . PATH_SEPARATOR . $allowed,
                '-d', 'display_errors=stderr',
                __DIR__ . '/Support/open_basedir_probe.php',
                $allowed,
                $outside,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors . $output);
        $this->assertSame([
            'blockedFolder' => true,
            'blocked'       => 'rootBlocked',
            'gone'          => 'rootBlocked',
            'allowed'       => null,
            'link'          => true,
        ], json_decode($output, true));
    }
}
