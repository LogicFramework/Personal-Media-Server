<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Home, the lists, title pages, search and My List are pages of the Browse module.

// Design preview with sample data; answers 404 unless Config\Pms::$uiPreview is on.
$routes->get('preview', 'Preview::home', ['filter' => 'profile']);
$routes->get('preview/movies', 'Preview::movies', ['filter' => 'profile']);
$routes->get('preview/titles/(:segment)', 'Preview::title/$1', ['filter' => 'profile']);

// Version, licenses and the TMDB attribution (MET-03).
$routes->get('about', 'About::index');

$routes->get('ping', 'Ping::index');

// What an app asks before it has a token, and the preflight a browser sends
// before a cross-origin API request (App\Filters\ApiCors adds the headers).
$routes->get('api/v1/server', 'ServerInfo::index');
$routes->options('api/(:any)', static fn () => service('response')->setStatusCode(204));
$routes->options('artwork/(:any)', static fn () => service('response')->setStatusCode(204));
