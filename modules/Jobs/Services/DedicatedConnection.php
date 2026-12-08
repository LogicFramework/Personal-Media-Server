<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Opens a database connection separate from the shared one.
 *
 * SQLite: a new connection object is a new connection. PostgreSQL:
 * Database::connect(null, false) is not enough: it creates a new object, but
 * pg_connect() hands out the existing server connection again for an
 * identical connection string. The application name makes the string differ,
 * and shows the connection in pg_stat_activity.
 */
final class DedicatedConnection
{
    /**
     * @param string $name letters, digits and dashes; one connection per name
     */
    public static function open(string $name): BaseConnection
    {
        $shared = Database::connect();
        // Connecting is what builds the connection string.
        $shared->initialize();

        $config = config(Database::class);
        $params = $config->{ENVIRONMENT === 'testing' ? 'tests' : $config->defaultGroup};

        if (SqliteBaseline::isSqlite($shared)) {
            return Database::connect($params, false);
        }

        $params['DSN'] = $shared->DSN . " application_name='" . preg_replace('/[^A-Za-z0-9-]/', '', $name) . "'";

        return Database::connect($params, false);
    }
}
