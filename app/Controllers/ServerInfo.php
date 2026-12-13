<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Support\Problem;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * GET /api/v1/server: lets an app check the address the user typed, before it
 * signs in. Says what this is, not which version of the software.
 */
class ServerInfo extends BaseController
{
    public function index(): ResponseInterface
    {
        $wanted = trim((string) $this->request->getHeaderLine('X-PMS-Contract'));

        // A client that insists on a revision this server does not speak is told so (contract §1).
        if ($wanted !== '' && ! in_array($wanted, ['1', '2'], true)) {
            return Problem::response(426, 'unsupported_contract', lang('Access.error.unsupported_contract'), extra: ['supported' => [1, 2]]);
        }

        return $this->response->setJSON(service('instanceInfo')->describe())->setHeader('Cache-Control', 'no-store');
    }
}
