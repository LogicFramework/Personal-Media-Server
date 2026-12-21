<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Contract revision 2 (docs/mobile-contract-v2.md). The anonymous ones are listed in
// Modules\Identity\Filters\DeviceRoutes; everything else needs a signed-in account.
$routes->group('api/v1', ['namespace' => 'Modules\Access\Controllers\Api'], static function (RouteCollection $routes): void {
    $routes->get('invitations/(:segment)', 'LoginApiController::invitation/$1');
    $routes->post('auth/code/start', 'LoginApiController::start');
    $routes->post('auth/code/resend', 'LoginApiController::resend');
    $routes->post('auth/code/verify', 'LoginApiController::verify');
    $routes->post('auth/password', 'LoginApiController::password');
    $routes->post('auth/two-factor', 'LoginApiController::twoFactor');
    $routes->post('auth/refresh', 'LoginApiController::refresh');
    $routes->post('auth/native/start', 'NativeApiController::start');
    $routes->post('auth/native/token', 'NativeApiController::token');

    $routes->patch('me', 'SelfApiController::updateMe');
    $routes->get('me/permissions', 'SelfApiController::permissions');
    $routes->get('sessions', 'SelfApiController::sessions');
    $routes->post('sessions/revoke-others', 'SelfApiController::revokeOthers');
    $routes->delete('sessions/(:segment)', 'SelfApiController::revoke/$1');
});

// Browser pages. Anonymous ones are excepted from the account filter in app/Config/Filters.php.
$routes->group('', ['namespace' => 'Modules\Access\Controllers'], static function (RouteCollection $routes): void {
    $routes->get('login', 'LoginController::show');
    $routes->post('login', 'LoginController::start');
    $routes->get('login/code', 'LoginController::code');
    $routes->post('login/code', 'LoginController::verify');
    $routes->post('login/resend', 'LoginController::resend');
    $routes->get('login/password', 'LoginController::password');
    $routes->post('login/password', 'LoginController::signInWithPassword');
    $routes->get('login/two-factor', 'LoginController::twoFactor');
    $routes->post('login/two-factor', 'LoginController::verifyTwoFactor');

    // One-button sign-in, as the administrator or a guest: development only (DevSignIn).
    if (ENVIRONMENT === 'development') {
        $routes->post('login/dev/(:segment)', 'DevLoginController::signIn/$1');
    }

    $routes->get('invite/(:segment)', 'InviteController::show/$1');
    $routes->post('invite/(:segment)', 'InviteController::start/$1');

    $routes->get('recover/(:segment)', 'RecoverController::show/$1');
    $routes->post('recover/(:segment)', 'RecoverController::redeem/$1');

    // The administrator's sign-in address, a form on the account page (Identity).
    $routes->post('account/email', 'AccountEmailController::update');

    $routes->get('app-signin', 'AppSigninController::show');
    $routes->post('app-signin', 'AppSigninController::decide');
});

// Administration of invitations, members and mail (same filters as modules/Admin).
$routes->group('admin', ['namespace' => 'Modules\Access\Controllers\Admin', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('invitations', 'InvitationController::index');
    $routes->get('invitations/search', 'InvitationController::search');
    $routes->post('invitations/review', 'InvitationController::review');
    $routes->post('invitations/edit', 'InvitationController::edit');
    $routes->post('invitations', 'InvitationController::create');
    $routes->post('invitations/(:num)/revoke', 'InvitationController::revoke/$1');
    $routes->post('invitations/(:num)/resend', 'InvitationController::resend/$1');

    $routes->get('members', 'MemberController::index');
    $routes->get('members/(:num)', 'MemberController::show/$1');
    $routes->post('members/(:num)/grants/(:num)/revoke', 'MemberController::revokeGrant/$1/$2');
    $routes->post('members/(:num)/grants/revoke-all', 'MemberController::revokeAll/$1');
    $routes->post('members/(:num)/suspend', 'MemberController::suspend/$1');
    $routes->post('members/(:num)/restore', 'MemberController::unsuspend/$1');
    $routes->post('members/(:num)/limits', 'MemberController::limits/$1');
    $routes->post('members/(:num)/email', 'MemberController::email/$1');
    $routes->post('members/(:num)/sessions/(:segment)/revoke', 'MemberController::revokeSession/$1/$2');

    $routes->get('mail', 'MailController::index');
    $routes->post('mail', 'MailController::saveMail');
    $routes->post('mail/test', 'MailController::test');
    $routes->post('mail/captcha', 'MailController::saveCaptcha');
    $routes->post('mail/server', 'MailController::saveServer');
});

// The local list of servers of this browser (the list itself lives in the browser, see servers.js).
$routes->get('servers', '\Modules\Access\Controllers\ServersController::show');
