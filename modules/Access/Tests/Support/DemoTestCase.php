<?php

declare(strict_types=1);

namespace Modules\Access\Tests\Support;

use App\Support\Demo;
use CodeIgniter\Shield\Entities\User;
use Config\Pms;

/**
 * Tests of the public demo: the switch is set per test and put back afterwards.
 */
abstract class DemoTestCase extends AccessTestCase
{
    private bool $demoBefore = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->demoBefore = config(Pms::class)->demo;
    }

    protected function tearDown(): void
    {
        config(Pms::class)->demo = $this->demoBefore;

        parent::tearDown();
    }

    protected function demo(bool $on = true): void
    {
        config(Pms::class)->demo = $on;
    }

    protected function demoAdmin(): User
    {
        return $this->admin(Demo::USERNAME, 'demo@example.test');
    }
}
