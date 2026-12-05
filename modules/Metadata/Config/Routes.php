<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Which pictures an account gets is decided by the catalog's visibility check.
$routes->get('images/(:num)', '\Modules\Metadata\Controllers\ImageController::show/$1', ['filter' => 'profile']);
