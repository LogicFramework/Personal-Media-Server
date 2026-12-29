<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Config\Pms;
use InvalidArgumentException;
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
    /** The steps of the assistant after the first administrator, in order. */
    public const STEPS = ['library', 'tmdb', 'devices', 'ready'];

    private const PASSABLE = ['tmdb', 'devices'];
    private const PASSED   = 'Welcome.passed';
    private const OPENED   = 'Welcome.opened';
    private const CLOSED   = 'Welcome.closed';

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
            'tmdb'    => config(Metadata::class)->token() !== '',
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
     * The step of the assistant (/welcome) to go on with: the first one not done.
     *
     * @return 'devices'|'library'|'ready'|'tmdb'
     */
    public function resumeStep(): string
    {
        if ($this->libraries->all() === []) {
            return 'library';
        }

        $passed = $this->passed();

        if (config(Metadata::class)->token() === '' && ! in_array('tmdb', $passed, true)) {
            return 'tmdb';
        }

        return in_array('devices', $passed, true) ? 'ready' : 'devices';
    }

    /**
     * Records that an optional step was seen or skipped.
     *
     * @throws InvalidArgumentException for a step that cannot be passed
     */
    public function pass(string $step): void
    {
        if (! in_array($step, self::PASSABLE, true)) {
            throw new InvalidArgumentException('Not a step that can be passed: ' . $step);
        }

        service('settings')->set(self::PASSED, implode(',', array_unique([...$this->passed(), $step])));
    }

    /** The assistant was finished or put off: it does not come up by itself again. */
    public function close(): void
    {
        service('settings')->set(self::CLOSED, '1');
    }

    /**
     * The assistant was started: from now on it comes up by itself until it is closed. Only the
     * first administrator's setup leads here, so an installation that was set up before the
     * assistant existed is never interrupted by it.
     */
    public function open(): void
    {
        if ((string) service('settings')->get(self::OPENED) !== '1') {
            service('settings')->set(self::OPENED, '1');
        }
    }

    /** Started and not yet finished or put off. */
    public function isOpen(): bool
    {
        return (string) service('settings')->get(self::OPENED) === '1' && (string) service('settings')->get(self::CLOSED) !== '1';
    }

    /**
     * @return list<string>
     */
    private function passed(): array
    {
        return array_values(array_intersect(self::PASSABLE, explode(',', (string) service('settings')->get(self::PASSED))));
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
