<?php

declare(strict_types=1);

namespace App\Filters;

use App\Support\Problem;
use CodeIgniter\Filters\CSRF as FrameworkCsrf;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\Security\Exceptions\SecurityException;

/**
 * CSRF protection that answers API requests with a problem document.
 */
class Csrf extends FrameworkCsrf
{
    public function before(RequestInterface $request, $arguments = null)
    {
        try {
            return parent::before($request, $arguments);
        } catch (SecurityException $e) {
            if ($request instanceof IncomingRequest && Problem::isApiRequest($request)) {
                return Problem::response(403, 'csrf_invalid', lang('App.error.csrf'));
            }

            throw $e;
        }
    }
}
