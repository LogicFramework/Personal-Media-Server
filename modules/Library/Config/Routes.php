<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Who may do what with a library is decided by LibraryAccess, not by the route.
$routes->group('libraries', ['namespace' => 'Modules\Library\Controllers', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('/', 'LibraryController::index');
    $routes->get('new', 'LibraryController::new');
    $routes->post('/', 'LibraryController::create');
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

$routes->group('admin/folders', ['namespace' => 'Modules\Library\Controllers', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'FolderAccessController::index');
    $routes->post('/', 'FolderAccessController::grant');
    $routes->post('(:num)/delete', 'FolderAccessController::revoke/$1');
});
