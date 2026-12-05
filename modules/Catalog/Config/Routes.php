<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// What an account sees is decided by Catalog from the libraries visible to it.
$routes->group('', ['namespace' => 'Modules\Catalog\Controllers', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('movies', 'CatalogController::movies');
    $routes->get('shows', 'CatalogController::shows');
    $routes->get('titles/(:num)', 'CatalogController::title/$1');
});
