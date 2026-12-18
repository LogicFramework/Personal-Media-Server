<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('play/(:num)', '\Modules\Playback\Controllers\PlayerController::show/$1', ['filter' => 'profile']);
$routes->get('party/(:segment)', '\Modules\Playback\Controllers\PartyController::join/$1', ['filter' => 'profile']);
$routes->get('remote', '\Modules\Playback\Controllers\RemoteController::index', ['filter' => 'profile']);

$routes->group('api/v1', ['namespace' => 'Modules\Playback\Controllers\Api', 'filter' => 'profile'], static function (RouteCollection $routes): void {
    $routes->post('playback', 'PlaybackController::create');
    $routes->get('playback/(:segment)', 'PlaybackController::show/$1');
    $routes->post('playback/(:segment)/seek', 'PlaybackController::seek/$1');
    $routes->delete('playback/(:segment)', 'PlaybackController::delete/$1');
    $routes->post('parties', 'PartyController::create');
    $routes->get('parties/(:segment)', 'PartyController::show/$1');
    $routes->put('parties/(:segment)', 'PartyController::update/$1');
    $routes->delete('parties/(:segment)', 'PartyController::delete/$1');
    $routes->get('remote/players', 'RemoteController::index');
    $routes->post('remote/players', 'RemoteController::register');
    $routes->put('remote/players/(:segment)', 'RemoteController::report/$1');
    $routes->delete('remote/players/(:segment)', 'RemoteController::close/$1');
    $routes->post('remote/players/(:segment)/commands', 'RemoteController::command/$1');
});

// No session and no cookie: the grant token in the path is the only credential.
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/file', '\Modules\Playback\Controllers\StreamController::file/$1');
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/hls/(:segment)', '\Modules\Playback\Controllers\StreamController::hls/$1/$2');
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/subtitles/(:segment)', '\Modules\Playback\Controllers\StreamController::subtitle/$1/$2');
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/thumbnails/(:segment)', '\Modules\Playback\Controllers\StreamController::thumbnail/$1/$2');
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/poster', '\Modules\Playback\Controllers\StreamController::poster/$1');
$routes->match(['POST', 'OPTIONS'], 'stream/(:segment)/progress', '\Modules\Playback\Controllers\StreamController::progress/$1');
