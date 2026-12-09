<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Config\Pms;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Status;
use Modules\Library\Services\LibraryService;
use Modules\Library\Support\MediaRoots;
use Modules\Metadata\Config\Metadata;

/**
 * What a new installation still needs after the first administrator exists. It only
 * reads; every step is done on the page that already exists for it.
 */
class SetupChecklist
{
    public function __construct(
        private readonly LibraryService $libraries,
        private readonly HealthReports $health,
    ) {
    }

    /**
     * @return array{roots: bool, library: bool, worker: bool, tmdb: bool, health: bool|null}
     *                                                                                        health is null until a check has been recorded
     */
    public function state(): array
    {
        $report = $this->health->latest();

        return [
            'roots'   => (new MediaRoots(config(Pms::class)->mediaRoots))->keys() !== [],
            'library' => $this->libraries->all() !== [],
            'worker'  => $this->health->isWorkerConnected(),
            'tmdb'    => config(Metadata::class)->tmdbToken !== '',
            'health'  => $report === null ? null : $this->noFailure($report['results']),
        ];
    }

    /** True once the steps that cannot be skipped are done (TMDB and the health check are optional). */
    public function isComplete(): bool
    {
        $state = $this->state();

        return $state['roots'] && $state['library'] && $state['worker'];
    }

    /**
     * @param list<CheckResult> $results
     */
    private function noFailure(array $results): bool
    {
        foreach ($results as $result) {
            if ($result->status === Status::Failed) {
                return false;
            }
        }

        return true;
    }
}
