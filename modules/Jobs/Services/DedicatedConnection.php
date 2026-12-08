<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Opens a database connection separate from the shared one: a new connection object is a new
 * SQLite connection, so a worker's heartbeats and results are not hidden by (or undone with)
 * the transaction of the handler it runs.
 */
final class DedicatedConnection
{
    public static function open(): BaseConnection
    {
        $config = config(Database::class);

        return Database::connect($config->{ENVIRONMENT === 'testing' ? 'tests' : $config->defaultGroup}, false);
    }
}
