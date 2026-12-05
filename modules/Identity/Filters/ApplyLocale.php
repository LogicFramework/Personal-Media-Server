<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Global filter "locale": the active profile's language replaces the one
 * negotiated from the browser.
 */
class ApplyLocale implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }

        $locale = service('activeProfile')->sessionLocale() ?? $request->getLocale();

        $request->setLocale($locale);
        service('language')->setLocale($request->getLocale());

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
