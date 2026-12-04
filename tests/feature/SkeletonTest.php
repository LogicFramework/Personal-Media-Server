<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * @internal
 */
final class SkeletonTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testHomePageShowsApplicationName(): void
    {
        $result = $this->get('/');

        $result->assertStatus(200);
        $result->assertSee('Personal Media Server');
    }

    public function testPingReturnsNoContent(): void
    {
        $this->get('ping')->assertStatus(204);
    }
}
