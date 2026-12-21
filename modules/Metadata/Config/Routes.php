<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Which pictures an account gets is decided by the catalog's visibility check.
$routes->get('images/(:num)', '\Modules\Metadata\Controllers\ImageController::show/$1', ['filter' => 'profile']);

// No session and no cookie: the signed value in the path is the only credential.
$routes->match(['GET', 'HEAD'], 'artwork/(:segment)', '\Modules\Metadata\Controllers\ArtworkController::show/$1');

$routes->group('admin', ['namespace' => 'Modules\Metadata\Controllers', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('review', 'ReviewController::index');
    $routes->get('tmdb-poster/(:segment)', 'ReviewController::poster/$1');
    $routes->get('titles/(:num)/match', 'ReviewController::title/$1');
    $routes->post('titles/(:num)/match', 'ReviewController::choose/$1');
    $routes->post('titles/(:num)/merge', 'ReviewController::merge/$1');
    $routes->post('titles/(:num)/no-record', 'ReviewController::withoutRecord/$1');
    $routes->post('titles/(:num)/automatic', 'ReviewController::automatic/$1');
    $routes->post('titles/(:num)/edit', 'ReviewController::edit/$1');
    $routes->post('titles/(:num)/rating', 'ReviewController::rating/$1');
});

// The same for apps (docs/API.md).
$routes->group('api/v1/admin', ['namespace' => 'Modules\Metadata\Controllers\Api', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('review', 'TitleController::review');
    $routes->get('titles', 'TitleController::index');
    $routes->get('titles/(:num)/match', 'TitleController::show/$1');
    $routes->get('titles/(:num)/search', 'TitleController::search/$1');
    $routes->post('titles/(:num)/match', 'TitleController::choose/$1');
    $routes->post('titles/(:num)/merge', 'TitleController::merge/$1');
    $routes->post('titles/(:num)/no-record', 'TitleController::withoutRecord/$1');
    $routes->post('titles/(:num)/automatic', 'TitleController::automatic/$1');
    $routes->patch('titles/(:num)', 'TitleController::edit/$1');
});
