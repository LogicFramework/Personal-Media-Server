<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// What an account sees is decided by the services asked, from the libraries visible to it.
$routes->group('', ['namespace' => 'Modules\Browse\Controllers', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('/', 'HomeController::index');
    $routes->get('movies', 'ListController::movies');
    $routes->get('shows', 'ListController::shows');
    // Several titles at once, from a list in selection mode.
    $routes->post('movies/watched', 'MarkController::movies');
    $routes->post('shows/watched', 'MarkController::shows');
    $routes->get('collections', 'CollectionController::index');
    $routes->get('collections/(:num)', 'CollectionController::show/$1');
    $routes->get('titles/(:num)', 'TitleController::show/$1');
    $routes->get('people/(:num)', 'PersonController::show/$1');
    $routes->get('people/(:num)/poster/(:segment)', 'PersonController::poster/$1/$2');
    $routes->get('search', 'SearchController::index');
    $routes->get('history', 'HistoryController::index');
    $routes->get('statistics', 'StatisticsController::index');
    $routes->get('calendar', 'CalendarController::index');
    // The lists a person names themselves; who may read or change one is decided by ListService.
    $routes->get('lists', 'CustomListController::index');
    $routes->post('lists', 'CustomListController::create');
    $routes->post('lists/items', 'CustomListController::addChosen');
    $routes->get('lists/(:num)', 'CustomListController::show/$1');
    $routes->post('lists/(:num)/rename', 'CustomListController::rename/$1');
    $routes->post('lists/(:num)/delete', 'CustomListController::delete/$1');
    $routes->post('lists/(:num)/share', 'CustomListController::share/$1');
    $routes->post('lists/(:num)/items', 'CustomListController::add/$1');
    $routes->post('lists/(:num)/items/(:num)/delete', 'CustomListController::remove/$1/$2');
    $routes->post('lists/(:num)/items/(:num)/move', 'CustomListController::move/$1/$2');
    // The header bell; what an account hears of is decided by Activity's Notifications.
    $routes->get('notifications', 'NotificationController::index');
    $routes->get('notifications/panel', 'NotificationController::panel');
    $routes->post('notifications/read', 'NotificationController::read');
    $routes->get('requests', 'RequestController::index');
    $routes->post('requests', 'RequestController::create');
    $routes->post('titles/(:num)/watched', 'MarkController::watched/$1');
    // Like and dislike; what may be marked is decided by Catalog and PersonPages.
    $routes->post('titles/(:num)/taste', 'TasteController::title/$1');
    $routes->post('people/(:num)/taste', 'TasteController::person/$1');
    $routes->post('titles/(:num)/continue/remove', 'MarkController::unwatched/$1');
    $routes->post('titles/(:num)/episodes/layout', 'TitleController::episodeLayout/$1');
    // Who may rescan is decided by LibraryAccess; both only queue a job.
    $routes->post('titles/(:num)/rescan', 'TitleController::rescan/$1');
});

$routes->group('', ['namespace' => 'Modules\Browse\Controllers', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->post('titles/(:num)/refresh', 'TitleController::refresh/$1');
});

// The same for apps (docs/API.md).
$routes->group('api/v1', ['namespace' => 'Modules\Browse\Controllers\Api', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('home', 'HomeController::index');
    $routes->get('search', 'SearchController::index');
    $routes->get('collections', 'CollectionController::index');
    $routes->get('collections/(:num)', 'CollectionController::show/$1');
    $routes->get('libraries', 'LibraryController::index');
    $routes->get('genres', 'LibraryController::genres');
    $routes->get('years', 'LibraryController::years');
    $routes->get('titles', 'TitleController::index');
    $routes->get('titles/(:num)', 'TitleController::show/$1');
    $routes->get('titles/(:num)/children', 'TitleController::children/$1');
    $routes->get('people/(:num)', 'PersonController::show/$1');
    $routes->get('lists', 'CustomListController::index');
    $routes->post('lists', 'CustomListController::create');
    $routes->get('lists/(:num)', 'CustomListController::show/$1');
    $routes->patch('lists/(:num)', 'CustomListController::update/$1');
    $routes->delete('lists/(:num)', 'CustomListController::delete/$1');
    $routes->put('lists/(:num)/items/(:num)', 'CustomListController::add/$1/$2');
    $routes->delete('lists/(:num)/items/(:num)', 'CustomListController::remove/$1/$2');
    $routes->put('lists/(:num)/order', 'CustomListController::order/$1');
    // Who may scan is decided by LibraryAccess.
    $routes->post('libraries/titles/(:num)/scan', 'TitleActionController::scan/$1');
});

$routes->group('api/v1/admin', ['namespace' => 'Modules\Browse\Controllers\Api', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->post('titles/(:num)/refresh', 'TitleActionController::refresh/$1');
});
