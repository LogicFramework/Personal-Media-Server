<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Config\Factories;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Pms;
use Config\Services as AppServices;
use Modules\Playback\Config\Services;

/**
 * PostgreSQL test database plus a throwaway media root.
 */
abstract class PlaybackTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;

    // Sessions refer to accounts, profiles and media files.
    protected $namespace;
    protected $refresh   = true;
    protected string $base;
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir() . '/pms-test-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/media';
        mkdir($this->root . '/Show', 0700, true);
        file_put_contents($this->root . '/a.mp4', 'file a');
        file_put_contents($this->root . '/Show/b #1 100% é?.mkv', 'file b');
        file_put_contents($this->base . '/secret.txt', 'outside the root');

        $config             = new Pms();
        $config->mediaRoots = 'main:' . $this->root;
        $config->cachePath  = $this->base . '/cache';
        Factories::injectMock('config', Pms::class, $config);
        Services::resetSingle('grants');
        Services::resetSingle('hlsCache');
        // The shared response would carry headers from one test into the next.
        AppServices::resetSingle('response');

        Time::setTestNow('2026-12-04 12:00:00', 'UTC');
    }

    protected function tearDown(): void
    {
        Time::setTestNow();
        exec('rm -rf ' . escapeshellarg($this->base));

        parent::tearDown();
    }

    protected function advance(string $interval): void
    {
        Time::setTestNow(Time::now('UTC')->modify('+' . $interval));
    }
}
