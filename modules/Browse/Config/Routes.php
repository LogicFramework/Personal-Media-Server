<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// What an account sees is decided by the services asked, from the libraries visible to it.
$routes->group('', ['namespace' => 'Modules\Browse\Controllers', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('/', 'HomeController::index');
    $routes->get('movies', 'ListController::movies');
    $routes->get('shows', 'ListController::shows');
    $routes->get('collections', 'CollectionController::index');
    $routes->get('collections/(:num)', 'CollectionController::show/$1');
    $routes->get('titles/(:num)', 'TitleController::show/$1');
    $routes->get('search', 'SearchController::index');
    $routes->get('my-list', 'MyListController::index');
    $routes->post('titles/(:num)/watched', 'MarkController::watched/$1');
    $routes->post('titles/(:num)/favorite', 'MarkController::favorite/$1');
    $routes->post('titles/(:num)/watchlist', 'MarkController::watchlist/$1');
});
