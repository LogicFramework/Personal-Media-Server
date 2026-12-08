<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;

/**
 * Results of recent scans of every library (ADM-03). Callers check that the one
 * asking is an administrator.
 */
final class ScanHistory
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return list<array<string, mixed>> scan_runs rows with library_name and started_epoch, newest first
     */
    public function recent(int $limit): array
    {
        $runs      = $this->db->prefixTable('scan_runs');
        $libraries = $this->db->prefixTable('libraries');
        $e         = Dialect::of($this->db);

        return $this->db->query(
            "SELECT r.*, l.name AS library_name, {$e->epoch('r.started_at')} AS started_epoch
             FROM {$runs} AS r JOIN {$libraries} AS l ON l.id = r.library_id
             ORDER BY r.id DESC LIMIT ?",
            [$limit],
        )->getResultArray();
    }
}
