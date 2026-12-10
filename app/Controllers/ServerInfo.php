<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * GET /api/v1/server: lets an app check the address the user typed, before it
 * signs in. Says what this is, not which version of the software.
 */
class ServerInfo extends BaseController
{
    public function index(): ResponseInterface
    {
        return $this->response->setJSON(['product' => 'pms', 'api' => 1]);
    }
}
