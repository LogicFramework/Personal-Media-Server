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

$routes->group('admin/files', ['namespace' => 'Modules\Catalog\Controllers', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'CorrectionController::index');
    $routes->get('(:num)', 'CorrectionController::file/$1');
    $routes->post('(:num)/movie', 'CorrectionController::movie/$1');
    $routes->post('(:num)/episodes', 'CorrectionController::episodes/$1');
    $routes->post('(:num)/ignore', 'CorrectionController::ignore/$1');
    $routes->post('(:num)/recognize', 'CorrectionController::again/$1');
});
