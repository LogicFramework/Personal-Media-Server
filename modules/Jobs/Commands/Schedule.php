<?php

declare(strict_types=1);

namespace Modules\Jobs\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\LogPruner;
use Modules\Jobs\Services\Scheduler;

final class Schedule extends BaseCommand
{
    protected $group       = 'Jobs';
    protected $name        = 'jobs:schedule';
    protected $description = 'Enqueues due periodic jobs, recovers stale ones and prunes old jobs and logs. Run once a minute.';
    protected $usage       = 'jobs:schedule';

    public function run(array $params): int
    {
        $config = config(Jobs::class);
        $db     = Database::connect();
        $queue  = new JobQueue($db, $config);

        $recovered = $queue->recoverStale();
        $enqueued  = (new Scheduler($db, $queue, $config))->enqueueDue();
        $pruned    = $queue->prune();
        (new LogPruner(WRITEPATH . 'logs', $config->keepLogDays))->prune();

        CLI::write(lang('Jobs.scheduled', [(string) count($enqueued), (string) $recovered, (string) $pruned]));

        return EXIT_SUCCESS;
    }
}
