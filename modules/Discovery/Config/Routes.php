<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Suggestions of the profile in the session; what it may mark or see a cover of is decided by SuggestionPages.
$routes->group('', ['namespace' => 'Modules\Discovery\Controllers', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->get('suggestions', 'DiscoverController::index');
    $routes->get('suggestions/wanted', 'DiscoverController::wanted');
    $routes->get('suggestions/hidden', 'DiscoverController::hidden');
    $routes->post('suggestions/mark', 'DiscoverController::mark');
    $routes->get('suggestions/cover/(:segment)/(:num)/(:segment)', 'DiscoverController::cover/$1/$2/$3');
});
