<?php

declare(strict_types=1);

namespace Modules\Jobs\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\CLI\SignalTrait;
use Config\Database;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\DedicatedConnection;
use Modules\Jobs\Services\JobOutcome;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\Worker;
use Modules\Jobs\Services\WorkerPresence;

final class Work extends BaseCommand
{
    // pcntl calls the handler from outside the class, so it must be public
    // (it is protected in CodeIgniter 4.7.6).
    use SignalTrait {
        handleSignal as public;
    }

    protected $group       = 'Jobs';
    protected $name        = 'jobs:work';
    protected $description = 'Runs queued background jobs until told to stop.';
    protected $usage       = 'jobs:work [--queue default,other] [--stop-when-empty] [--max-jobs 100] [--sleep 2]';
    protected $options     = [
        '--queue'           => 'Comma-separated queue names. Default: default.',
        '--stop-when-empty' => 'Exit when no job is due.',
        '--max-jobs'        => 'Exit after this many jobs.',
        '--sleep'           => 'Seconds to wait when idle.',
    ];

    public function run(array $params): int
    {
        $queue         = array_key_exists('queue', $params) ? $params['queue'] : (CLI::getOption('queue') ?? 'default');
        $maxJobs       = array_key_exists('max-jobs', $params) ? $params['max-jobs'] : (CLI::getOption('max-jobs') ?? '0');
        $sleep         = array_key_exists('sleep', $params) ? $params['sleep'] : CLI::getOption('sleep');
        $stopWhenEmpty = array_key_exists('stop-when-empty', $params) || CLI::getOption('stop-when-empty') !== null;

        $queues = is_string($queue) ? array_values(array_filter(array_map(trim(...), explode(',', $queue)))) : [];

        if ($queues === [] || ! $this->isNumber($maxJobs) || ($sleep !== null && ! $this->isNumber($sleep))) {
            CLI::error(lang('Jobs.invalidOptions'));

            return EXIT_ERROR;
        }

        $config = config(Jobs::class);
        $worker = new Worker(
            // A connection of its own: see Worker.
            new JobQueue(DedicatedConnection::open(Worker::CONNECTION_NAME), $config),
            $config,
            Database::connect(),
            new WorkerPresence($config),
        );

        $this->resetState();
        $this->registerSignals([SIGTERM, SIGINT, SIGQUIT, SIGHUP]);
        CLI::write(lang('Jobs.workerStarted', [implode(', ', $queues)]));

        try {
            $worker->run(
                $queues,
                $this->shouldTerminate(...),
                static function (JobOutcome $outcome): void {
                    CLI::write(lang('Jobs.jobFinished', [
                        (string) $outcome->job->id,
                        $outcome->job->type,
                        $outcome->status === null ? lang('Jobs.lost') : lang('Jobs.status.' . $outcome->status->value),
                    ]));
                },
                $stopWhenEmpty,
                (int) $maxJobs,
                $sleep === null ? null : (int) $sleep,
            );
        } finally {
            $this->unregisterSignals();
        }

        CLI::write(lang('Jobs.workerStopped'));

        return EXIT_SUCCESS;
    }

    /**
     * Runs from the signal handler, while a job may still be in progress.
     */
    protected function onInterruption(int $signal): void
    {
        CLI::write(lang('Jobs.stopping'), 'yellow');
    }

    private function isNumber(mixed $value): bool
    {
        return is_string($value) && ctype_digit($value);
    }
}
