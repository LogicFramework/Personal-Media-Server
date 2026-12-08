<?php

declare(strict_types=1);

namespace App\Database;

/**
 * A yes/no column as the database driver returns it: PostgreSQL gives true or "t", SQLite 1.
 */
final class Flag
{
    public static function is(mixed $value): bool
    {
        return in_array($value, [true, 't', 'true', '1', 1], true);
    }
}
