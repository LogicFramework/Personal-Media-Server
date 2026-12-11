<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Admin\Config\Services;
use Modules\Library\Controllers\Api\ManagementController;

/**
 * The server at a glance (ADM-01).
 */
class OverviewController extends ManagementController
{
    public function index(): ResponseInterface
    {
        return $this->response->setJSON(Services::overview()->counts());
    }
}
