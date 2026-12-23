<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use App\Database\Dialect;
use App\Support\Demo;
use Closure;
use CodeIgniter\Database\BaseConnection;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\Scheduler;
use Modules\Jobs\Services\WorkerPresence;
use Modules\Playback\Services\Hls\SupervisorLock;
use Throwable;

/**
 * The job worker, the stream supervisor and the per-minute scheduler. Each is
 * recognized by what it leaves visible: a heartbeat file, a file lock and
 * the jobs it enqueued. This also works when they run in other containers.
 */
final class ProcessesCheck implements HealthCheck
{
    /** Minutes beyond its interval before a scheduled job counts as overdue. */
    private const SCHEDULER_GRACE_MINUTES = 3;

    /**
     * @param Closure(): BaseConnection $connect
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly SupervisorLock $supervisorLock,
        private readonly Jobs $jobs,
    ) {
    }

    public function label(): Text
    {
        return Text::of('Admin.doctor.processes.label');
    }

    public function run(): array
    {
        return [
            $this->guard(Text::of('Admin.doctor.processes.worker'), $this->worker(...)),
            $this->guard(Text::of('Admin.doctor.processes.supervisor'), $this->supervisor(...)),
            $this->guard(Text::of('Admin.doctor.processes.scheduler'), $this->scheduler(...)),
        ];
    }

    /**
     * Without the database the supervisor can still be checked.
     *
     * @param Closure(Text): CheckResult $check
     */
    private function guard(Text $name, Closure $check): CheckResult
    {
        try {
            return $check($name);
        } catch (Throwable $e) {
            return CheckResult::failed($name, Text::of('Admin.doctor.checkBroke', [$e::class]));
        }
    }

    private function worker(Text $name): CheckResult
    {
        return (new WorkerPresence($this->jobs))->isAlive(($this->connect)())
            ? CheckResult::ok($name, Text::of('Admin.doctor.processes.workers'))
            : CheckResult::failed($name, Text::of('Admin.doctor.processes.noWorker'));
    }

    private function supervisor(Text $name): CheckResult
    {
        return $this->supervisorLock->isHeld()
            ? CheckResult::ok($name, Text::of('Admin.doctor.processes.running'))
            : CheckResult::failed($name, Text::of('Admin.doctor.processes.noSupervisor'));
    }

    private function scheduler(Text $name): CheckResult
    {
        $entries = $this->jobs->schedule;

        // The public demo enqueues only some of them: an entry it holds back proves nothing.
        if (Demo::on()) {
            $entries = array_filter($entries, fn (array $entry): bool => in_array($entry['type'], $this->jobs->demoTypes, true));
        }

        if ($entries === []) {
            return CheckResult::skipped($name, Text::of('Admin.doctor.processes.nothingScheduled'));
        }

        // The most frequent entry shows soonest that the scheduler has stopped.
        uasort($entries, static fn (array $a, array $b): int => $a['everyMinutes'] <=> $b['everyMinutes']);
        $entry = (string) array_key_first($entries);

        $db  = ($this->connect)();
        $e   = Dialect::of($db);
        $row = $db->query(
            "SELECT ({$e->epoch('now()')} - {$e->epoch('created_at')}) / 60 AS age,
                    CAST(status IN ('queued', 'running') AS int) AS active
             FROM " . $db->prefixTable('jobs') . ' WHERE dedupe_key = ? ORDER BY id DESC LIMIT 1',
            [Scheduler::KEY_PREFIX . $entry],
        )->getRowArray();

        if ($row === null) {
            return CheckResult::failed($name, Text::of('Admin.doctor.processes.neverScheduled'));
        }

        $age = (int) $row['age'];

        if ($age <= $entries[$entry]['everyMinutes'] + self::SCHEDULER_GRACE_MINUTES) {
            return CheckResult::ok($name, Text::of('Admin.doctor.processes.lastScheduled', [(string) $age]));
        }

        // Nothing new is enqueued while the last job waits or runs.
        return (int) $row['active'] === 1
            ? CheckResult::warning($name, Text::of('Admin.doctor.processes.waiting', [(string) $age]))
            : CheckResult::failed($name, Text::of('Admin.doctor.processes.overdue', [(string) $age]));
    }
}
