<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Services\Artwork\CandidatePosters;
use Modules\Metadata\Services\Artwork\ImageDownloader;

/**
 * The covers on the correction page come from this server's cache, never from TMDB's address.
 *
 * @internal
 */
final class CandidatePostersTest extends CIUnitTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms-posters-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }

        parent::tearDown();
    }

    public function testAPosterIsFetchedOnceAndThenServedFromTheCache(): void
    {
        $urls  = [];
        $body  = bin2hex(random_bytes(4));
        $posts = $this->posters(static function (string $url) use (&$urls, $body): string {
            $urls[] = $url;

            return $body;
        });

        $first  = $posts->bytes('abc_123-X.jpg');
        $second = $posts->bytes('abc_123-X.jpg');

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        $this->assertSame(['https://image.tmdb.org/t/p/w185/abc_123-X.jpg'], $urls);
    }

    public function testOnlyTmdbPosterNamesAreAccepted(): void
    {
        $called = false;
        $posts  = $this->posters(static function () use (&$called): string {
            $called = true;

            return 'x';
        });

        foreach (['../secret.jpg', 'a/b.jpg', 'logo.svg', 'a.gif', '', '.jpg', 'a b.jpg'] as $name) {
            $this->assertNull($posts->bytes($name), $name);
        }

        $this->assertFalse($called);
    }

    public function testAnUnreachableImageServerGivesNothing(): void
    {
        $posts = $this->posters(static function (): string {
            throw new ProviderUnavailableException('down');
        });

        $this->assertNull($posts->bytes('abc.jpg'));
    }

    /** @param callable(string): string $download */
    private function posters(callable $download): CandidatePosters
    {
        $config     = new Metadata();
        $downloader = new class ($config, $download) extends ImageDownloader {
            /** @param callable(string): string $fetch */
            public function __construct(Metadata $config, private $fetch)
            {
                parent::__construct(service('curlrequest'), $config);
            }

            public function download(string $url): string
            {
                return ($this->fetch)($url);
            }
        };

        return new CandidatePosters($downloader, $config, $this->dir);
    }
}
