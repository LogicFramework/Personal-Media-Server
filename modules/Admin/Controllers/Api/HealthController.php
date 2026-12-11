<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Admin\Config\Services;
use Modules\Admin\Health\CheckResult;
use Modules\Library\Controllers\Api\ManagementController;

/**
 * The health check recorded by the worker (ADM-05). Nothing here runs a program.
 */
class HealthController extends ManagementController
{
    public function index(): ResponseInterface
    {
        $reports = Services::healthReports();
        $report  = $reports->latest();

        return $this->response->setJSON([
            'checked_at'       => $this->iso($report['checkedAt'] ?? null),
            'requested'        => $reports->isRequested(),
            'worker_connected' => $reports->isWorkerConnected(),
            'results'          => array_map(static fn (CheckResult $result): array => [
                'status' => $result->status->value,
                'name'   => $result->name,
                'detail' => $result->detail,
            ], $report['results'] ?? []),
        ]);
    }

    public function run(): ResponseInterface
    {
        $queued = Services::healthReports()->requestBy((int) $this->account()->id, $this->request->getIPAddress());

        return $this->response->setStatusCode(202)->setJSON(['queued' => $queued]);
    }
}
