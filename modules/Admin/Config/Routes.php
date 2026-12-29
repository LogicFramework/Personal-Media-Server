<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Administrators only. Controllers ask for the password again before changes of
// accounts and settings. /admin/folders belongs to the Library module.
$routes->group('admin', ['namespace' => 'Modules\Admin\Controllers', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'DashboardController::index');

    $routes->get('users', 'UserController::index');
    $routes->get('users/(:num)', 'UserController::show/$1');
    $routes->post('users/(:num)/role', 'UserController::role/$1');
    $routes->post('users/(:num)/password', 'UserController::password/$1');
    $routes->post('users/(:num)/disable', 'UserController::disable/$1');
    $routes->post('users/(:num)/enable', 'UserController::enable/$1');
    $routes->post('users/(:num)/delete', 'UserController::delete/$1');
    $routes->post('users/(:num)/devices/(:num)/delete', 'UserController::removeDevice/$1/$2');
    $routes->post('users/(:num)/two-factor/disable', 'UserController::disableTwoFactor/$1');

    $routes->get('jobs', 'JobController::index');
    $routes->get('jobs/status', 'JobController::status');
    $routes->post('jobs/failed/retry', 'JobController::retryFailed');
    $routes->post('jobs/failed/delete', 'JobController::deleteFailed');
    $routes->post('jobs/(:num)/retry', 'JobController::retry/$1');
    $routes->post('jobs/(:num)/cancel', 'JobController::cancel/$1');

    $routes->get('streams', 'StreamController::index');
    $routes->post('streams/(:segment)/stop', 'StreamController::stop/$1');

    $routes->get('settings', 'SettingsController::index');
    $routes->post('settings', 'SettingsController::save');
    $routes->post('settings/cast', 'SettingsController::saveCast');
    $routes->post('settings/transcoding', 'SettingsController::saveTranscoding');
    $routes->post('settings/reset', 'SettingsController::reset');

    $routes->get('setup', 'SetupController::index');
    $routes->post('setup/tmdb', 'SetupController::saveTmdb');
    $routes->post('setup/tmdb/remove', 'SetupController::removeTmdb');
    $routes->post('setup/assistant', 'SetupController::again');

    $routes->get('health', 'HealthController::index');
    $routes->post('health', 'HealthController::run');
    $routes->get('playback-check/(:num)', 'PlaybackCheckController::show/$1');
    $routes->post('playback-check/(:num)', 'PlaybackCheckController::run/$1');

    $routes->get('server', 'ServerController::index');
    $routes->post('server/clean', 'ServerController::clean');
    $routes->post('server/alerts', 'ServerController::alerts');
    $routes->get('viewing', 'ViewingController::index');
    $routes->get('report', 'ReportController::index');
    $routes->get('episodes', 'EpisodeController::index');
    $routes->get('storage', 'StorageController::index');
    $routes->get('statistics', 'StatisticsController::index');
    $routes->get('requests', 'RequestController::index');
    $routes->post('requests/(:num)', 'RequestController::update/$1');

    $routes->get('integrations', 'IntegrationController::index');
    $routes->post('integrations/key', 'IntegrationController::createKey');
    $routes->post('integrations/key/revoke', 'IntegrationController::revokeKey');
    $routes->post('integrations/targets', 'IntegrationController::addTarget');
    $routes->post('integrations/targets/(:num)/test', 'IntegrationController::testTarget/$1');
    $routes->post('integrations/targets/(:num)/delete', 'IntegrationController::removeTarget/$1');

    $routes->get('import', 'ImportController::index');
    $routes->post('import', 'ImportController::start');
    $routes->get('import/(:num)', 'ImportController::show/$1');
    $routes->get('import/(:num)/not-found', 'ImportController::unmatched/$1');
    $routes->post('import/(:num)/preview', 'ImportController::preview/$1');
    $routes->post('import/(:num)/run', 'ImportController::run/$1');
    $routes->post('import/(:num)/cancel', 'ImportController::cancel/$1');

    $routes->get('update', 'UpdateController::index');
    $routes->post('update/check', 'UpdateController::check');
    $routes->get('update/panel', 'UpdateController::panel');
    $routes->post('update/auto', 'UpdateController::automatic');
    $routes->post('update/run', 'UpdateController::run');
});

// The same for an app (docs/API.md): the filters answer with problem documents.
$routes->group('api/v1/admin', ['namespace' => 'Modules\Admin\Controllers\Api', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('overview', 'OverviewController::index');

    $routes->get('users', 'UserController::index');
    $routes->get('users/(:num)', 'UserController::show/$1');
    $routes->put('users/(:num)/role', 'UserController::role/$1');
    $routes->put('users/(:num)/password', 'UserController::password/$1');
    $routes->post('users/(:num)/disable', 'UserController::disable/$1');
    $routes->post('users/(:num)/enable', 'UserController::enable/$1');
    $routes->delete('users/(:num)', 'UserController::delete/$1');
    $routes->delete('users/(:num)/devices/(:num)', 'UserController::removeDevice/$1/$2');

    $routes->get('jobs', 'JobController::index');
    $routes->get('scans', 'JobController::scans');
    $routes->get('activity', 'JobController::activity');
    $routes->post('jobs/(:num)/retry', 'JobController::retry/$1');
    $routes->post('jobs/(:num)/cancel', 'JobController::cancel/$1');

    $routes->get('playback-sessions', 'StreamController::index');
    $routes->delete('playback-sessions/(:segment)', 'StreamController::stop/$1');

    $routes->get('settings', 'SettingsController::index');
    $routes->patch('settings', 'SettingsController::update');
    $routes->put('settings/cast', 'SettingsController::updateCast');
    $routes->put('settings/transcoding', 'SettingsController::updateTranscoding');
    $routes->post('settings/reset', 'SettingsController::reset');

    $routes->get('health', 'HealthController::index');
    $routes->post('health', 'HealthController::run');
});

// Sonarr, Radarr or a script asks for a scan (ADM-08). No session: the integration key is checked by
// the controller, and the route is listed in Modules\Identity\Filters\DeviceRoutes as anonymous.
$routes->post('api/v1/integrations/scan', 'ScanTriggerController::scan', ['namespace' => 'Modules\Admin\Controllers\Api']);

// The assistant after the first administrator. Its start page redirect is the filter "welcome".
$routes->group('welcome', ['namespace' => 'Modules\Admin\Controllers', 'filter' => ['profile', 'admin']], static function (RouteCollection $routes): void {
    $routes->get('/', 'WelcomeController::index');
    $routes->get('library', 'WelcomeController::library');
    $routes->post('library', 'WelcomeController::createLibrary');
    $routes->get('tmdb', 'WelcomeController::tmdb');
    $routes->post('tmdb', 'WelcomeController::saveTmdb');
    $routes->get('devices', 'WelcomeController::devices');
    $routes->get('certificate', 'WelcomeController::certificate');
    $routes->post('skip/(:segment)', 'WelcomeController::skip/$1');
    $routes->get('ready', 'WelcomeController::ready');
    $routes->post('finish', 'WelcomeController::finish');
    $routes->post('later', 'WelcomeController::later');
});
