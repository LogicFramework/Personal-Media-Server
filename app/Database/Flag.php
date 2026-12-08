<?php

declare(strict_types=1);

namespace App\Database;

/**
 * A yes/no column as the database driver returns it: SQLite gives 1 or 0, as a number or a string.
 */
final class Flag
{
    public static function is(mixed $value): bool
    {
        return in_array($value, [true, '1', 1], true);
    }
}
