<?php

declare(strict_types=1);

namespace App\Database;

use CodeIgniter\Database\BaseConnection;

/**
 * Mutual exclusion inside a transaction (ADR-18).
 *
 * SQLite has one writer at a time and every transaction of the application begins
 * immediate, so the code inside one is exclusive and no lock is needed. PostgreSQL
 * (until T10.9) takes an advisory lock that ends with the transaction.
 */
final class Locks
{
    /**
     * Call inside a transaction only.
     */
    public static function exclusive(BaseConnection $db, string $key): void
    {
        if (SqliteBaseline::isSqlite($db)) {
            return;
        }

        $db->query('SELECT pg_advisory_xact_lock(hashtext(?))', [$key]);
    }
}
