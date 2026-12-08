<?php

declare(strict_types=1);

namespace App\Database\Sqlite;

use CodeIgniter\Database\SQLite3\Forge as BaseForge;

/**
 * The framework's SQLite3 forge under the namespace of the application's driver.
 *
 * The framework emits `ALTER TABLE ... ADD CONSTRAINT ... UNIQUE` for unique keys unless
 * the driver name is literally "SQLite3"; SQLite cannot do that, so those statements
 * become `CREATE UNIQUE INDEX` here.
 */
class Forge extends BaseForge
{
    /**
     * @return list<string>
     */
    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
    protected function _processIndexes(string $table, bool $asQuery = false): array
    {
        $sqls = parent::_processIndexes($table, $asQuery);

        return array_map(static function (string $sql): string {
            $rewritten = preg_replace(
                '/^ALTER TABLE (\S+) ADD CONSTRAINT (\S+) UNIQUE \((.*)\)$/s',
                'CREATE UNIQUE INDEX $2 ON $1 ($3)',
                $sql,
            );

            return $rewritten ?? $sql;
        }, $sqls);
    }
}
