<?php

declare(strict_types=1);

namespace Modules\Sources\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Controllers\Api\ApiController;

/**
 * Tells an administrator that the module is switched on. It is only routed then.
 */
class StatusController extends ApiController
{
    public function show(): ResponseInterface
    {
        return $this->response->removeHeader('Cache-Control')->setHeader('Cache-Control', 'no-store')
            ->setJSON(['enabled' => true, 'sources' => 0]);
    }
}
