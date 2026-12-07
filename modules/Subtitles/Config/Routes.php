<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->group('api/v1', ['namespace' => 'Modules\Subtitles\Controllers\Api', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('files/(:num)/subtitle-search', 'SubtitleSearchController::show/$1');
    $routes->post('files/(:num)/subtitle-search', 'SubtitleSearchController::search/$1');
    $routes->post('files/(:num)/subtitle-downloads', 'SubtitleSearchController::download/$1');
    $routes->get('subtitle-downloads/(:num)', 'SubtitleSearchController::downloadStatus/$1');
});
