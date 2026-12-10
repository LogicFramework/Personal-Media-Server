<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('play/(:num)', '\Modules\Playback\Controllers\PlayerController::show/$1', ['filter' => 'profile']);

$routes->group('api/v1', ['namespace' => 'Modules\Playback\Controllers\Api', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->post('playback', 'PlaybackController::create');
    $routes->get('playback/(:segment)', 'PlaybackController::show/$1');
    $routes->post('playback/(:segment)/seek', 'PlaybackController::seek/$1');
    $routes->delete('playback/(:segment)', 'PlaybackController::delete/$1');
});

// No session and no cookie: the grant token in the path is the only credential.
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/file', '\Modules\Playback\Controllers\StreamController::file/$1');
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/hls/(:segment)', '\Modules\Playback\Controllers\StreamController::hls/$1/$2');
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/subtitles/(:segment)', '\Modules\Playback\Controllers\StreamController::subtitle/$1/$2');
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/poster', '\Modules\Playback\Controllers\StreamController::poster/$1');
$routes->match(['POST', 'OPTIONS'], 'stream/(:segment)/progress', '\Modules\Playback\Controllers\StreamController::progress/$1');
