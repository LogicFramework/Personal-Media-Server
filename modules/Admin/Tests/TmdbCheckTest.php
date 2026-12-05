<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Health\Checks\TmdbCheck;
use Modules\Admin\Health\Status;
use Modules\Admin\Tests\Support\HealthTestCase;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Services\Tmdb\TmdbClient;
use Modules\Metadata\Tests\Support\FakeTransport;
use Modules\Metadata\Tests\Support\MemoryLogger;

/**
 * @internal
 */
final class TmdbCheckTest extends HealthTestCase
{
    private const TOKEN = 'fake-token-for-tests-0123456789';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = FakeTransport::create();
    }

    public function testSkippedWithoutAToken(): void
    {
        $this->assertSame(Status::Skipped, (new TmdbCheck(null))->run()[0]->status);
    }

    public function testPassesWhenTmdbAcceptsTheToken(): void
    {
        $this->transport->respond(['success' => true, 'status_code' => 1]);

        $results = $this->check()->run();

        $this->assertSame(Status::Ok, $results[0]->status);
        $this->assertSame('https://api.themoviedb.org/3/authentication', $this->transport->url());
        $this->assertStringNotContainsString(self::TOKEN, $this->text($results));
    }

    public function testARejectedTokenFails(): void
    {
        $this->transport->respond(['success' => false, 'status_code' => 7], 401);

        $results = $this->check()->run();

        $this->assertSame(Status::Failed, $results[0]->status);
        $this->assertStringNotContainsString(self::TOKEN, $this->text($results));
    }

    public function testAnUnreachableTmdbOnlyWarns(): void
    {
        $this->transport->fail();

        $results = $this->check()->run();

        $this->assertSame(Status::Warning, $results[0]->status);
        $this->assertStringContainsString('timed out', $this->text($results));
        $this->assertStringNotContainsString(self::TOKEN, $this->text($results));
    }

    private function check(): TmdbCheck
    {
        $config              = new Metadata();
        $config->tmdbToken   = self::TOKEN;
        $config->apiBaseUrl  = 'https://api.themoviedb.org/3/';
        $config->maxAttempts = 1;

        return new TmdbCheck(new TmdbClient($this->transport, $config, new MemoryLogger()));
    }
}
