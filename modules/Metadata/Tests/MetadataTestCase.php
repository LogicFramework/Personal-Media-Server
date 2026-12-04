<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Services\Tmdb\TmdbClient;
use Modules\Metadata\Services\Tmdb\TmdbProvider;
use Modules\Metadata\Tests\Support\FakeTransport;
use Modules\Metadata\Tests\Support\MemoryLogger;

/**
 * @internal
 */
abstract class MetadataTestCase extends CIUnitTestCase
{
    protected const TOKEN = 'fake-token-for-tests-0123456789';

    protected FakeTransport $transport;
    protected MemoryLogger $logger;
    protected Metadata $config;

    /** @var list<int> seconds the client asked to wait */
    protected array $waits = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = FakeTransport::create();
        $this->logger    = new MemoryLogger();
        $this->waits     = [];

        // Fixed values, so that a developer's .env cannot change the results.
        $this->config                      = new Metadata();
        $this->config->tmdbToken           = self::TOKEN;
        $this->config->language            = 'en-US';
        $this->config->apiBaseUrl          = 'https://api.themoviedb.org/3/';
        $this->config->imageBaseUrl        = 'https://image.tmdb.org/t/p/';
        $this->config->maxAttempts         = 3;
        $this->config->maxRetryWaitSeconds = 10;
    }

    protected function tearDown(): void
    {
        Time::setTestNow();

        parent::tearDown();
    }

    protected function client(): TmdbClient
    {
        return new TmdbClient($this->transport, $this->config, $this->logger, function (int $seconds): void {
            $this->waits[] = $seconds;
        });
    }

    protected function provider(): TmdbProvider
    {
        return new TmdbProvider($this->client(), $this->config);
    }
}
