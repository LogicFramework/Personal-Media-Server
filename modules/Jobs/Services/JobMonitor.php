<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;

/**
 * The queue as an administrator reads it (ADM-03). Changes go through JobQueue.
 */
final class JobMonitor
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return array<string, int> number of jobs by status, every status included
     */
    public function counts(): array
    {
        $counts = [];

        foreach (JobStatus::cases() as $status) {
            $counts[$status->value] = 0;
        }

        $rows = $this->db->query(
            'SELECT status, count(*) AS total FROM ' . $this->db->prefixTable('jobs') . ' GROUP BY status',
        )->getResultArray();

        foreach ($rows as $row) {
            $counts[$row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Jobs that gave up at or after a moment, so that old failures stop counting once they are past.
     */
    public function failedSince(int $epoch): int
    {
        $dialect = Dialect::of($this->db);

        return (int) $this->db->query(
            "SELECT count(*) AS total FROM {$this->db->prefixTable('jobs')}
             WHERE status = 'failed' AND {$dialect->epoch('updated_at')} >= ?",
            [$epoch],
        )->getRow()->total;
    }

    /**
     * Newest first.
     *
     * @return list<array{job: Job, createdAt: int, updatedAt: int}>
     */
    public function page(?JobStatus $status, int $page, int $perPage): array
    {
        $table   = $this->db->prefixTable('jobs');
        $dialect = Dialect::of($this->db);
        $where = $status === null ? '' : 'WHERE status = ?';
        $binds = $status === null ? [] : [$status->value];

        $rows = $this->db->query(
            "SELECT *, {$dialect->epoch('created_at')} AS created_epoch,
                    {$dialect->epoch('updated_at')} AS updated_epoch
             FROM {$table} {$where} ORDER BY id DESC LIMIT ? OFFSET ?",
            [...$binds, $perPage, (max(1, $page) - 1) * $perPage],
        )->getResultArray();

        return array_map(static fn (array $row): array => [
            'job'       => Job::fromRow($row),
            'createdAt' => (int) $row['created_epoch'],
            'updatedAt' => (int) $row['updated_epoch'],
        ], $rows);
    }
}
