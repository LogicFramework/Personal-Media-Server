<?php

/*
 * The environment testing is reserved for PHPUnit testing. It has special
 * conditions built into the framework at various places to assist with that.
 * You can’t use it for your development.
 */

/*
 |--------------------------------------------------------------------------
 | ERROR DISPLAY
 |--------------------------------------------------------------------------
 | In development, we want to show as many errors as possible to help
 | make sure they don't make it to production. And save us hours of
 | painful debugging.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

/*
 |--------------------------------------------------------------------------
 | DEBUG BACKTRACES
 |--------------------------------------------------------------------------
 | If true, this constant will tell the error screens to display debug
 | backtraces along with the other error information. If you would
 | prefer to not see this, set this value to false.
 */
defined('SHOW_DEBUG_BACKTRACE') || define('SHOW_DEBUG_BACKTRACE', true);

/*
 |--------------------------------------------------------------------------
 | DEBUG MODE
 |--------------------------------------------------------------------------
 | Debug mode is an experimental flag that can allow changes throughout
 | the system. It's not widely used currently, and may not survive
 | release of the framework.
 */
defined('CI_DEBUG') || define('CI_DEBUG', true);

/*
 |--------------------------------------------------------------------------
 | NO TMDB TOKEN FROM .env
 |--------------------------------------------------------------------------
 | The tests never use a developer's TMDB token: with one, every scan in a
 | test asks the real TMDB, and a test that sets a fake token leaves shared
 | services that then fail with it. phpunit.dist.xml cannot blank it, because
 | .env replaces empty values; this file runs after .env is read. A test
 | that needs a token sets its own (Modules\Metadata\Tests\Support\FakeTmdb).
 */
foreach (['pms.tmdbToken', 'pms_tmdbToken', 'metadata.tmdbToken', 'metadata_tmdbToken'] as $name) {
    unset($_ENV[$name], $_SERVER[$name]);
    putenv($name);
}
