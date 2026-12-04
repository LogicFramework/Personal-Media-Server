<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Health check for containers and monitoring. Reveals nothing.
 */
class Ping extends BaseController
{
    public function index(): ResponseInterface
    {
        // Non-HTML content type keeps the debug toolbar from adding a body.
        return $this->response->setStatusCode(204)->setContentType('text/plain');
    }
}
