<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Services\Matching\TitleMatcher;
use Modules\Metadata\Services\Tmdb\TmdbProvider;

/**
 * @internal
 */
final class ConfigurationTest extends CIUnitTestCase
{
    public function testReadsTheTokenFromTheDocumentedSetting(): void
    {
        $env    = $_ENV['pms.tmdbToken'] ?? null;
        $server = $_SERVER['pms.tmdbToken'] ?? null;

        $_ENV['pms.tmdbToken'] = $_SERVER['pms.tmdbToken'] = ' fake-from-environment ';

        try {
            $this->assertSame('fake-from-environment', (new Metadata())->tmdbToken);
        } finally {
            unset($_ENV['pms.tmdbToken'], $_SERVER['pms.tmdbToken']);

            if ($env !== null) {
                $_ENV['pms.tmdbToken'] = $env;
            }

            if ($server !== null) {
                $_SERVER['pms.tmdbToken'] = $server;
            }
        }
    }

    public function testServicesAreDiscovered(): void
    {
        $this->assertInstanceOf(TmdbProvider::class, service('metadataProvider'));
        $this->assertInstanceOf(TitleMatcher::class, service('titleMatcher'));
    }
}
