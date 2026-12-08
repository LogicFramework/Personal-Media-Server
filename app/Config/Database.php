<?php

namespace Config;

use CodeIgniter\Database\Config;

/**
 * Database Configuration
 *
 * PMS stores everything in one SQLite file (ADR-18). Select its path with
 * `database.default.database`: a bare name lives in `writable/`, an absolute path is used as it is.
 */
class Database extends Config
{
    /**
     * The directory that holds the Migrations and Seeds directories.
     */
    public string $filesPath = APPPATH . 'Database' . DIRECTORY_SEPARATOR;

    /**
     * Lets you choose which connection group to use if no other is specified.
     */
    public string $defaultGroup = 'default';

    /**
     * The database of the application.
     *
     * @var array<string, mixed>
     */
    public array $default = [
        'database'    => 'pms.db',
        'DBDriver'    => 'App\Database\Sqlite',
        'DBPrefix'    => '',
        'DBDebug'     => true,
        'swapPre'     => '',
        'failover'    => [],
        'foreignKeys' => true,
        'busyTimeout' => 5000,
        'synchronous' => 1,
        'dateFormat'  => [
            'date'     => 'Y-m-d',
            'datetime' => 'Y-m-d H:i:s',
            'time'     => 'H:i:s',
        ],
    ];

    /**
     * The PostgreSQL database that `php spark pms:import-postgres` reads once (T10.8), selected with
     * `database.import.*`. Nothing else uses it.
     *
     * @var array<string, mixed>
     */
    public array $import = [
        'DSN'      => '',
        'hostname' => 'localhost',
        'username' => '',
        'password' => '',
        'database' => '',
        'DBDriver' => 'Postgre',
        'DBPrefix' => '',
        'pConnect' => false,
        'DBDebug'  => true,
        'charset'  => 'utf8',
        'port'     => 5432,
    ];

    /**
     * This database connection is used when running PHPUnit database tests: a file of its own
     * in `writable/`, wiped by the tests. Give each parallel run its own file with
     * `database.tests.database`.
     *
     * @var array<string, mixed>
     */
    public array $tests = [
        'database'    => 'pms-test.db',
        'DBDriver'    => 'App\Database\Sqlite',
        'DBPrefix'    => '',
        'DBDebug'     => true,
        'swapPre'     => '',
        'failover'    => [],
        'foreignKeys' => true,
        'busyTimeout' => 5000,
        'synchronous' => 0,
        'dateFormat'  => [
            'date'     => 'Y-m-d',
            'datetime' => 'Y-m-d H:i:s',
            'time'     => 'H:i:s',
        ],
    ];

    public function __construct()
    {
        parent::__construct();

        // Ensure that we always set the database group to 'tests' if
        // we are currently running an automated test suite, so that
        // we don't overwrite live data on accident.
        if (ENVIRONMENT === 'testing') {
            $this->defaultGroup = 'tests';
        }
    }
}
