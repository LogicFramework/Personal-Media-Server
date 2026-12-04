<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests\Support;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\Job;
use Modules\Jobs\Services\JobQueue;

abstract class JobsTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace = 'Modules\Jobs';
    protected Jobs $config;
    protected JobQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();

        // The queue relies on PostgreSQL, see docs/DEPLOYMENT.md for the test database.
        $this->assertSame('Postgre', $this->db->DBDriver, 'Job tests need the PostgreSQL test database.');

        $this->config                    = new Jobs();
        $this->config->handlers          = ['test' => ScriptedHandler::class];
        $this->config->schedule          = [];
        $this->config->maxAttempts       = 3;
        $this->config->retryBaseDelay    = 30;
        $this->config->retryMaxDelay     = 3600;
        $this->config->staleAfter        = 300;
        $this->config->heartbeatInterval = 0;
        $this->config->keepFinishedDays  = 7;
        $this->config->keepFailedDays    = 30;

        $this->queue = new JobQueue($this->db, $this->config);
        ScriptedHandler::reset();
    }

    protected function job(int $id): Job
    {
        $job = $this->queue->find($id);
        $this->assertNotNull($job);

        return $job;
    }

    /**
     * Moves timestamps of a job into the past, instead of waiting.
     */
    protected function age(int $id, int $seconds, string ...$columns): void
    {
        $set = implode(', ', array_map(
            static fn (string $column): string => "{$column} = {$column} - make_interval(secs => {$seconds})",
            $columns,
        ));

        $this->db->query('UPDATE ' . $this->db->prefixTable('jobs') . " SET {$set} WHERE id = ?", [$id]);
    }

    protected function secondsUntilAvailable(int $id): int
    {
        $row = $this->db->query(
            'SELECT round(extract(epoch FROM available_at - now()))::int AS wait FROM '
            . $this->db->prefixTable('jobs') . ' WHERE id = ?',
            [$id],
        )->getRowArray();

        return (int) $row['wait'];
    }

    protected function countJobs(): int
    {
        return $this->db->table('jobs')->countAllResults();
    }
}
