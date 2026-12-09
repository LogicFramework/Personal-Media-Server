<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Admin\Health\DirectoryFixer;
use Modules\Library\Tests\Support\TemporaryDirectory;

/**
 * `pms:doctor --fix` creates missing directories and nothing else.
 *
 * @internal
 */
final class DirectoryFixerTest extends CIUnitTestCase
{
    private TemporaryDirectory $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = new TemporaryDirectory();
        mkdir($this->base->path . '/writable');
        mkdir($this->base->path . '/media');
    }

    public function testItCreatesWhatIsMissingAndLeavesWhatExists(): void
    {
        mkdir($this->base->path . '/writable/logs');
        file_put_contents($this->base->path . '/writable/logs/keep.log', 'x');

        $done = (new DirectoryFixer($this->base->path . '/writable/', $this->base->path . '/cache', [$this->base->path . '/media']))->fix();

        $this->assertCount(4, $done);
        $this->assertSame([true], array_values(array_unique(array_column($done, 'created'))));
        $this->assertDirectoryExists($this->base->path . '/writable/cache');
        $this->assertDirectoryExists($this->base->path . '/writable/uploads');
        $this->assertDirectoryExists($this->base->path . '/cache');
        $this->assertSame('x', file_get_contents($this->base->path . '/writable/logs/keep.log'));
        $this->assertSame([], (new DirectoryFixer($this->base->path . '/writable/', $this->base->path . '/cache', []))->fix());
    }

    public function testItNeverCreatesAnythingInsideAMediaRoot(): void
    {
        $media = $this->base->path . '/media';

        $done = (new DirectoryFixer($this->base->path . '/writable', $media . '/deep/cache', [$media]))->fix();

        $refused = array_values(array_filter($done, static fn (array $item): bool => ! $item['created']));
        $this->assertSame([['path' => $media . '/deep/cache', 'created' => false]], $refused);
        $this->assertDirectoryDoesNotExist($media . '/deep');
        $this->assertSame([], array_diff(scandir($media), ['.', '..']));
    }

    public function testNoCachePathMeansOnlyTheWritableFolders(): void
    {
        $done = (new DirectoryFixer($this->base->path . '/writable', '', []))->fix();

        $this->assertCount(4, $done);
    }
}
