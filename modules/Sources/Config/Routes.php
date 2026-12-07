<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;
use Modules\Sources\Config\Sources;

/** @var RouteCollection $routes */

// Disabled: nothing is registered, so every address of the module is a 404.
if (! config(Sources::class)->enabled) {
    return;
}

$routes->group('api/v1/admin/sources', ['namespace' => 'Modules\Sources\Controllers\Api', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('status', 'StatusController::show');
});
