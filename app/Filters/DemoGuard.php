<?php

declare(strict_types=1);

namespace App\Filters;

use App\Support\Demo;
use App\Support\DemoRules;
use App\Support\Problem;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Global filter "demo": in the public demo, answers what DemoRules refuses before
 * any account or CSRF check, on every address, so no route is left out.
 */
class DemoGuard implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (
            ! Demo::on()
            || ! $request instanceof IncomingRequest
            // The method after spoofing, as the router uses it.
            || ! DemoRules::refuses($request->getMethod(), $request->getPath(), (array) $request->getGet())
        ) {
            return null;
        }

        // A player of another origin reads this one; no session is opened for it.
        if (str_starts_with(trim($request->getPath(), '/'), 'stream/')) {
            return $this->problem()->setHeader('Access-Control-Allow-Origin', '*');
        }

        if (Problem::isApiRequest($request) || str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $this->problem();
        }

        if (in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return service('response', null, false)
                ->setStatusCode(403)
                ->setBody(view('components/demo_hidden'));
        }

        return redirect()->to($this->previousPage(), 303)->with('error', lang('App.demo.refused'))->withCookies();
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    /**
     * The page the visitor last saw, from the session only: a Referer may name any
     * address. A panel fetched by a script is not a page, so that goes home too.
     */
    private function previousPage(): string
    {
        $url  = session('_ci_previous_url');
        $path = is_string($url) ? trim((string) parse_url($url, PHP_URL_PATH), '/') : '';

        return is_string($url) && preg_match('#(\A|/)(notifications|admin/update)/panel\z#', $path) !== 1 ? $url : '/';
    }

    private function problem(): ResponseInterface
    {
        return Problem::response(403, 'demo_mode', lang('App.demo.refused'));
    }
}
