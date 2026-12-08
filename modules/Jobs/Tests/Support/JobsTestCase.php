<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests\Support;

use App\Database\Dialect;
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
        $sqlite = Dialect::of($this->db)->isSqlite();
        $set    = implode(', ', array_map(
            static fn (string $column): string => $sqlite
                ? "{$column} = datetime({$column}, '-{$seconds} seconds')"
                : "{$column} = {$column} - make_interval(secs => {$seconds})",
            $columns,
        ));

        $this->db->query('UPDATE ' . $this->db->prefixTable('jobs') . " SET {$set} WHERE id = ?", [$id]);
    }

    protected function secondsUntilAvailable(int $id): int
    {
        $wait = Dialect::of($this->db)->isSqlite()
            ? "CAST(strftime('%s', available_at) AS INTEGER) - CAST(strftime('%s', 'now') AS INTEGER)"
            : 'round(extract(epoch FROM available_at - now()))::int';
        $row = $this->db->query("SELECT {$wait} AS wait FROM " . $this->db->prefixTable('jobs') . ' WHERE id = ?', [$id])->getRowArray();

        return (int) $row['wait'];
    }

    protected function countJobs(): int
    {
        return $this->db->table('jobs')->countAllResults();
    }
}
