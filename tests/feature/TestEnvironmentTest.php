<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Metadata\Config\Metadata;

/**
 * The tests run without a developer's TMDB token, whatever .env holds: with one, every scan in a
 * test asks the real TMDB, and a test that set a fake token leaves services that fail with it.
 *
 * @internal
 */
final class TestEnvironmentTest extends CIUnitTestCase
{
    public function testNoTmdbTokenComesFromTheEnvironment(): void
    {
        // A failure names the variable, never its value: the value is a credential.
        foreach (['pms.tmdbToken', 'pms_tmdbToken', 'metadata.tmdbToken'] as $name) {
            $this->assertTrue((string) env($name, '') === '', "{$name} is set in the tests' environment.");
        }

        $this->assertTrue((new Metadata())->tmdbToken === '', 'Metadata has a TMDB token in the tests.');
    }
}
