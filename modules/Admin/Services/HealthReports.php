<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Status;
use Modules\Admin\Health\Text;
use Modules\Admin\Jobs\HealthCheckJob;
use Modules\Identity\Services\AuditLog;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\PushResult;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\WorkerPresence;

/**
 * The health check as the web interface sees it. PHP-FPM runs no programs: it
 * asks the worker for a check and reads what the worker recorded.
 */
class HealthReports
{
    private const TABLE       = 'health_reports';
    private const REQUEST_KEY = 'health_check:requested';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly JobQueue $queue,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * Replaces the recorded report.
     *
     * @param list<CheckResult> $results
     */
    public function record(array $results): void
    {
        $json = json_encode(array_map(static fn (CheckResult $result): array => [
            'status' => $result->status->value,
            'name'   => $result->nameText->toArray(),
            'detail' => $result->detailText->toArray(),
        ], $results), JSON_THROW_ON_ERROR);

        $table = $this->db->prefixTable(self::TABLE);
        $this->db->query(
            "INSERT INTO {$table} (id, results, checked_at) VALUES (1, ?, now())
             ON CONFLICT (id) DO UPDATE SET results = excluded.results, checked_at = excluded.checked_at",
            [$json],
        );
    }

    /**
     * @return array{checkedAt: int, results: list<CheckResult>}|null texts in the current language
     */
    public function latest(): ?array
    {
        $row = $this->db->query(
            'SELECT results, ' . Dialect::of($this->db)->epoch('checked_at') . ' AS checked_at FROM '
            . $this->db->prefixTable(self::TABLE) . ' WHERE id = 1',
        )->getRowArray();

        if ($row === null) {
            return null;
        }

        $results = array_map(static fn (array $result): CheckResult => new CheckResult(
            Status::from($result['status']),
            Text::fromArray($result['name']),
            Text::fromArray($result['detail']),
        ), json_decode($row['results'], true, 512, JSON_THROW_ON_ERROR));

        return ['checkedAt' => (int) $row['checked_at'], 'results' => array_values($results)];
    }

    /** Asks for a check now; while one asked for is waiting or running, no other is added. */
    public function request(): PushResult
    {
        return $this->queue->push(HealthCheckJob::TYPE, priority: 10, maxAttempts: 1, dedupeKey: self::REQUEST_KEY);
    }

    /**
     * A check an administrator asks for, which is recorded.
     *
     * @return bool false when one was already waiting or running
     */
    public function requestBy(int $actorId, ?string $address): bool
    {
        if (! $this->request()->created) {
            return false;
        }

        $this->audit->record('health.requested', $actorId, address: $address);

        return true;
    }

    public function isRequested(): bool
    {
        return $this->queue->isActive(self::REQUEST_KEY);
    }

    /** Seen in the database, so it can be told even while no job gets done. */
    public function isWorkerConnected(): bool
    {
        return (new WorkerPresence(config(Jobs::class)))->isAlive($this->db);
    }
}
