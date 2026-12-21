<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Status;
use Modules\Identity\Services\AccountService;
use Modules\Jobs\Services\JobMonitor;
use Modules\Playback\Services\Sessions\StreamMonitor;

/**
 * The server at a glance (ADM-01). Callers check that the one asking is an
 * administrator.
 */
class Overview
{
    public function __construct(
        private readonly SetupChecklist $setup,
        private readonly HealthReports $health,
        private readonly JobMonitor $jobs,
        private readonly AccountService $accounts,
        private readonly StreamMonitor $streams,
    ) {
    }

    /**
     * @return array{setup_open: bool, accounts: int, streams: int, waiting: int, failed: int, problems: int|null}
     *         problems is null before the first health check
     */
    public function counts(): array
    {
        $report = $this->health->latest();
        $jobs   = $this->jobs->counts();

        return [
            'setup_open' => ! $this->setup->isComplete(),
            'accounts'   => count($this->accounts->all()),
            'streams'    => count(array_filter($this->streams->active(), static fn (array $s): bool => $s['inUse'])),
            'waiting'    => $jobs['queued'] + $jobs['running'],
            'failed'     => $jobs['failed'],
            'problems'   => $report === null ? null : count(array_filter(
                $report['results'],
                static fn (CheckResult $result): bool => $result->status === Status::Failed,
            )),
        ];
    }
}
