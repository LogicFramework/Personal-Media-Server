<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Shield's own routes are deliberately not registered: no registration or magic links.
$routes->group('', ['namespace' => 'Modules\Identity\Controllers'], static function (RouteCollection $routes): void {
    $routes->post('logout', 'LoginController::signOut');

    $routes->get('account', 'AccountController::show');
    $routes->post('account/password', 'AccountController::password');
    $routes->post('account/identity', 'AccountController::identity');
    $routes->post('account/sessions/revoke-others', 'AccountController::revokeOtherSessions');
    $routes->post('account/sessions/(:segment)/revoke', 'AccountController::revokeSession/$1');
    $routes->post('account/devices/(:num)/delete', 'DeviceListController::delete/$1');

    // Two-factor sign-in of the account itself (ACC-03; administrators in this version).
    $routes->get('account/two-factor', 'TwoFactorController::show');
    $routes->post('account/two-factor/setup', 'TwoFactorController::setup');
    $routes->post('account/two-factor/enable', 'TwoFactorController::enable');
    $routes->post('account/two-factor/recovery-codes', 'TwoFactorController::recoveryCodes');
    $routes->post('account/two-factor/disable', 'TwoFactorController::disable');

    // Approving a television's code. Signed out, a visit comes back here after signing in.
    $routes->get('pair', 'PairController::show');
    $routes->post('pair', 'PairController::decide');

    // Open only while no account exists, and only with the code from the server (ACC-02).
    $routes->get('setup', 'SetupController::show');
    $routes->post('setup', 'SetupController::create');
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
});
