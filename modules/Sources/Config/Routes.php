<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;
use Modules\Sources\Config\Sources;

/** @var RouteCollection $routes */

// Disabled: nothing is registered, so every address of the module is a 404.
if (! config(Sources::class)->enabled) {
    return;
}

$routes->group('api/v1/admin/sources', ['namespace' => 'Modules\Sources\Controllers\Api', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('status', 'StatusController::show');
});

$routes->group('admin/sources', ['namespace' => 'Modules\Sources\Controllers\Web', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'SourcesController::index');
    $routes->post('/', 'SourcesController::create');

    // The AI pages come before the numbered ones.
    $routes->get('ai', 'AiController::index');
    $routes->post('ai/providers', 'AiController::add');
    $routes->post('ai/providers/(:segment)/enabled', 'AiController::enabled/$1');
    $routes->post('ai/providers/(:segment)/key', 'AiController::key/$1');
    $routes->post('ai/limits', 'AiController::budget');

    $routes->get('(:segment)', 'SourcesController::show/$1');
    $routes->post('(:segment)', 'SourcesController::update/$1');
    $routes->post('(:segment)/resume', 'SourcesController::resume/$1');
    $routes->post('(:segment)/scan', 'SourcesController::scan/$1');
    $routes->post('(:segment)/shows', 'SourcesController::addShow/$1');
    $routes->post('(:segment)/delete', 'SourcesController::delete/$1');
    $routes->post('(:segment)/shows/remove', 'SourcesController::removeShow/$1');
    $routes->post('(:segment)/shows/update', 'SourcesController::updateShow/$1');
    $routes->post('(:segment)/ai', 'SourcesController::setAi/$1');
    $routes->post('(:segment)/rules/rollback', 'SourcesController::rollback/$1');
    $routes->post('(:segment)/rules/(:segment)/activate', 'SourcesController::activate/$1/$2');
    $routes->post('(:segment)/rules/(:segment)/reject', 'SourcesController::reject/$1/$2');
    $routes->post('(:segment)/downloads/authorize', 'SourcesController::authorize/$1');
    $routes->post('(:segment)/downloads/revoke', 'SourcesController::revoke/$1');
    $routes->post('(:segment)/tasks/(:segment)/approve', 'SourcesController::approveTask/$1/$2');
});

// The profile comes from the session; no request names one.
$routes->group('following', ['namespace' => 'Modules\Sources\Controllers\Web', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('/', 'FollowingController::index');
    $routes->post('/', 'FollowingController::follow');
    $routes->get('(:segment)/watch/(:segment)/(:segment)', 'FollowingController::watch/$1/$2/$3');
    $routes->post('(:segment)/download/(:segment)/(:segment)', 'FollowingController::download/$1/$2/$3');
    $routes->get('(:segment)/poster', 'FollowingController::poster/$1');
    $routes->get('(:segment)', 'FollowingController::show/$1');
    $routes->post('(:segment)/unfollow', 'FollowingController::unfollow/$1');
    $routes->post('(:segment)/specials', 'FollowingController::specials/$1');
});
