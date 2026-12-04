<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
// No session and no cookie: the grant token in the path is the only credential.
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/file', '\Modules\Playback\Controllers\StreamController::file/$1');
$routes->match(['GET', 'HEAD', 'OPTIONS'], 'stream/(:segment)/hls/(:segment)', '\Modules\Playback\Controllers\StreamController::hls/$1/$2');
