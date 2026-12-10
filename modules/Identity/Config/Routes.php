<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Shield's own routes are deliberately not registered: no registration or magic links.
$routes->group('', ['namespace' => 'Modules\Identity\Controllers'], static function (RouteCollection $routes): void {
    $routes->get('login', 'LoginController::show');
    $routes->post('login', 'LoginController::signIn');
    $routes->post('logout', 'LoginController::signOut');

    $routes->get('account', 'AccountController::show');
    $routes->post('account/password', 'AccountController::password');
    $routes->post('account/devices/(:num)/delete', 'DeviceListController::delete/$1');

    // Approving a television's code. Signed out, a visit comes back here after signing in.
    $routes->get('pair', 'PairController::show');
    $routes->post('pair', 'PairController::decide');

    // Open only while no account exists, and only with the code from the server (ACC-02).
    $routes->get('setup', 'SetupController::show');
    $routes->post('setup', 'SetupController::create');

    $routes->get('profiles', 'ProfileController::index');
    $routes->get('profiles/new', 'ProfileController::new');
    $routes->post('profiles', 'ProfileController::create');
    $routes->get('profiles/(:num)/pin', 'ProfileController::pin/$1');
    $routes->post('profiles/(:num)/select', 'ProfileController::select/$1');
    $routes->get('profiles/(:num)/edit', 'ProfileController::edit/$1');
    $routes->post('profiles/(:num)', 'ProfileController::update/$1');
    $routes->post('profiles/(:num)/delete', 'ProfileController::delete/$1');
});

$routes->group('api/v1', ['namespace' => 'Modules\Identity\Controllers\Api'], static function (RouteCollection $routes): void {
    $routes->post('auth/login', 'SessionController::signIn');
    $routes->post('auth/logout', 'SessionController::signOut');
    $routes->post('auth/confirm', 'SessionController::confirm');
    $routes->get('me', 'SessionController::me');

    // Anonymous (Filters\DeviceRoutes): an app trades a username and password for a token.
    $routes->post('devices', 'DeviceController::create');
    // Anonymous too: a television asks for a code and polls until someone approves it.
    $routes->post('devices/pair', 'DeviceController::pair');
    $routes->post('devices/pair/token', 'DeviceController::pairToken');
    $routes->get('devices', 'DeviceController::index');
    $routes->delete('devices/(:num)', 'DeviceController::delete/$1');

    $routes->get('profiles', 'ProfileController::index');
    $routes->post('profiles', 'ProfileController::create');
    $routes->patch('profiles/(:num)', 'ProfileController::update/$1');
    $routes->delete('profiles/(:num)', 'ProfileController::delete/$1');
    $routes->post('profiles/(:num)/select', 'ProfileController::select/$1');
});
