<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index', ['filter' => 'profile']);
$routes->get('movies', 'Home::movies', ['filter' => 'profile']);
$routes->get('shows', 'Home::shows', ['filter' => 'profile']);
$routes->get('search', 'Home::search', ['filter' => 'profile']);
$routes->get('my-list', 'Home::myList', ['filter' => 'profile']);

// Design preview with sample data; answers 404 unless Config\Pms::$uiPreview is on.
$routes->get('preview', 'Preview::home', ['filter' => 'profile']);
$routes->get('preview/movies', 'Preview::movies', ['filter' => 'profile']);
$routes->get('preview/titles/(:segment)', 'Preview::title/$1', ['filter' => 'profile']);

$routes->get('ping', 'Ping::index');
