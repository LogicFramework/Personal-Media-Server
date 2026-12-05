<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Tests\Support\TemporaryDirectory;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Services\Artwork\ArtworkStore;
use Modules\Metadata\Services\BoundedCurlRequest;

/**
 * What an answer from outside and a wrongly set cache directory cannot do.
 *
 * @internal
 */
final class DownloadLimitsTest extends CIUnitTestCase
{
    public function testAnAnswerLargerThanExpectedIsGivenUp(): void
    {
        $directory = new TemporaryDirectory();
        $directory->file('answer.bin', str_repeat('x', 200_000));

        $this->expectException(InvalidResponseException::class);

        $this->fetch(1_000, $directory->path . '/answer.bin');
    }

    public function testAnAnswerWithinTheLimitArrivesWhole(): void
    {
        $directory = new TemporaryDirectory();
        $directory->file('answer.bin', 'small');

        $this->assertSame('small', $this->fetch(1_000, $directory->path . '/answer.bin'));
    }

    public function testTheSweepDeletesOnlyFilesTheStoreNamed(): void
    {
        $cache  = new TemporaryDirectory();
        $hash   = str_repeat('a', 64);
        $ours   = ["artwork/aa/{$hash}.jpg", "artwork/aa/{$hash}.png.0123456789ab.part"];
        $others = ['artwork/A Film (2001).mkv', 'artwork/aa/poster.jpg', "artwork/{$hash}.jpg"];

        foreach ([...$ours, ...$others] as $name) {
            $cache->file($name, 'content');
            touch($cache->path . '/' . $name, time() - 7200);
        }

        $this->assertSame(2, (new ArtworkStore($cache->path))->sweep([]));

        foreach ($others as $name) {
            $this->assertFileExists($cache->path . '/' . $name);
        }
    }

    /** Reads a local file through the same transfer code a download uses. */
    private function fetch(int $limit, string $path): string
    {
        $send = $this->getPrivateMethodInvoker(BoundedCurlRequest::create($limit), 'sendRequest');

        return $send([CURLOPT_URL => 'file://' . $path, CURLOPT_RETURNTRANSFER => true]);
    }
}
