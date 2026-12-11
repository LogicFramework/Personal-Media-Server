<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group('admin/files', ['namespace' => 'Modules\Catalog\Controllers', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'CorrectionController::index');
    $routes->get('(:num)', 'CorrectionController::file/$1');
    $routes->post('(:num)/movie', 'CorrectionController::movie/$1');
    $routes->post('(:num)/episodes', 'CorrectionController::episodes/$1');
    $routes->post('(:num)/ignore', 'CorrectionController::ignore/$1');
    $routes->post('(:num)/recognize', 'CorrectionController::again/$1');
});

// The same for apps (docs/API.md).
$routes->group('api/v1/admin/files', ['namespace' => 'Modules\Catalog\Controllers\Api', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'FileController::index');
    $routes->get('(:num)', 'FileController::show/$1');
    $routes->post('(:num)/movie', 'FileController::movie/$1');
    $routes->post('(:num)/episodes', 'FileController::episodes/$1');
    $routes->post('(:num)/ignore', 'FileController::ignore/$1');
    $routes->post('(:num)/recognize', 'FileController::recognize/$1');
});
