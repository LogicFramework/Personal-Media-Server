<?php

declare(strict_types=1);

namespace Modules\Admin\Tests\Support;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Library\Controllers\Api\ManagementController;

/**
 * A change that asks for the password again, for as long as no route here does.
 */
final class ConfirmationProbe extends ManagementController
{
    public function index(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $this->confirmed();

            return $this->noContent();
        });
    }
}
