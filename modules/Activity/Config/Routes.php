<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// The profile comes from the session; no request names one.
$routes->group('api/v1', ['namespace' => 'Modules\Activity\Controllers\Api', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('continue-watching', 'ActivityController::continueWatching');
    $routes->get('history', 'ActivityController::history');
    $routes->get('titles/(:num)/state', 'ActivityController::state/$1');
    $routes->get('titles/(:num)/next', 'ActivityController::next/$1');
    $routes->put('titles/(:num)/watched', 'ActivityController::markWatched/$1');
    $routes->delete('titles/(:num)/watched', 'ActivityController::clearWatched/$1');
});
