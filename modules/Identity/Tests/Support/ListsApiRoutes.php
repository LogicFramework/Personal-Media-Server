<?php

declare(strict_types=1);

namespace Modules\Identity\Tests\Support;

use Config\Services;

/**
 * The registered API routes, for the tests that must name each of them.
 */
trait ListsApiRoutes
{
    /**
     * @return list<string> "METHOD path" of every route under api, sorted
     */
    private function apiRoutes(): array
    {
        // Its own collection: other tests add routes to the shared one.
        $collection = Services::routes(false)->loadRoutes();
        $routes     = [];

        // getRoutes() adds the routes registered for any method to each verb.
        foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'TRACE', 'CONNECT'] as $verb) {
            foreach (array_keys($collection->getRoutes($verb)) as $pattern) {
                $pattern = ltrim((string) $pattern, '/');

                if ($pattern === 'api' || str_starts_with($pattern, 'api/')) {
                    $routes[] = $verb . ' ' . str_replace(['([0-9]+)', '([^/]+)'], '{id}', $pattern);
                }
            }
        }

        sort($routes);

        return $routes;
    }
}
