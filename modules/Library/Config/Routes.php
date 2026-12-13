<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Who may do what with a library is decided by LibraryAccess, not by the route.
$routes->group('libraries', ['namespace' => 'Modules\Library\Controllers', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('/', 'LibraryController::index');
    $routes->get('new', 'LibraryController::new');
    $routes->post('/', 'LibraryController::create');
    $routes->post('scan-all', 'LibraryController::scanAll');
    $routes->get('(:num)', 'LibraryController::show/$1');
    $routes->post('(:num)', 'LibraryController::update/$1');
    $routes->post('(:num)/scan', 'LibraryController::scan/$1');
    $routes->post('(:num)/kind', 'LibraryController::kind/$1');
    $routes->get('(:num)/folders/new', 'LibraryController::newFolder/$1');
    $routes->post('(:num)/folders', 'LibraryController::addFolder/$1');
    $routes->post('(:num)/folders/(:num)/delete', 'LibraryController::removeFolder/$1/$2');
    $routes->post('(:num)/sharing', 'LibraryController::share/$1');
    $routes->post('(:num)/purge-missing', 'LibraryController::purgeMissing/$1');
    $routes->post('(:num)/delete', 'LibraryController::delete/$1');
});

// The same for apps (docs/API.md). GET api/v1/libraries is the list for viewing, in Browse.
$routes->group('api/v1/libraries', ['namespace' => 'Modules\Library\Controllers\Api', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('manage', 'LibraryController::index');
    $routes->get('browse', 'LibraryController::browse');
    $routes->post('/', 'LibraryController::create');
    $routes->get('(:num)', 'LibraryController::show/$1');
    $routes->patch('(:num)', 'LibraryController::update/$1');
    $routes->post('(:num)/scan', 'LibraryController::scan/$1');
    $routes->put('(:num)/kind', 'LibraryController::kind/$1');
    $routes->post('(:num)/folders', 'LibraryController::addFolder/$1');
    $routes->delete('(:num)/folders/(:num)', 'LibraryController::removeFolder/$1/$2');
    $routes->put('(:num)/sharing', 'LibraryController::share/$1');
    $routes->post('(:num)/purge-missing', 'LibraryController::purgeMissing/$1');
    $routes->delete('(:num)', 'LibraryController::delete/$1');
});

$routes->group('api/v1/admin/folders', ['namespace' => 'Modules\Library\Controllers\Api', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'FolderAccessController::index');
    $routes->post('/', 'FolderAccessController::grant');
    $routes->delete('(:num)', 'FolderAccessController::revoke/$1');
});

$routes->group('admin/folders', ['namespace' => 'Modules\Library\Controllers', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'FolderAccessController::index');
    $routes->post('/', 'FolderAccessController::grant');
    $routes->post('(:num)/delete', 'FolderAccessController::revoke/$1');
});
