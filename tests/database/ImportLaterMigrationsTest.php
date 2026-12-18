<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Import\PostgresImporter;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The import refuses a schema that differs from PostgreSQL's, so every migration
 * written after the move must be listed. Checked without a PostgreSQL server.
 *
 * @internal
 */
final class ImportLaterMigrationsTest extends CIUnitTestCase
{
    /** The last migration PostgreSQL installations have. */
    private const LAST_ON_POSTGRES = '2026-12-08-100100';

    public function testEveryLaterMigrationIsKnownToTheImport(): void
    {
        $later = [];

        foreach (glob(ROOTPATH . 'modules/*/Database/Migrations/*.php') ?: [] as $file) {
            $version = substr(basename($file), 0, strlen(self::LAST_ON_POSTGRES));

            if ($version > self::LAST_ON_POSTGRES) {
                $later[$version] = true;
            }
        }

        $known = (new \ReflectionClassConstant(PostgresImporter::class, 'LATER_MIGRATIONS'))->getValue();
        $this->assertSame([], array_values(array_diff(array_keys($later), $known)));
    }

    /** PostgreSQL has none of the tables those migrations create, so the import must know them. */
    public function testEveryTableOfALaterMigrationIsKnownToTheImport(): void
    {
        $created = [];
        $renamed = [];

        foreach (glob(ROOTPATH . 'modules/*/Database/Migrations/*.php') ?: [] as $file) {
            if (substr(basename($file), 0, strlen(self::LAST_ON_POSTGRES)) <= self::LAST_ON_POSTGRES) {
                continue;
            }

            $source = (string) file_get_contents($file);
            preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?([a-z_]+)/i', $source, $matches);
            $created = [...$created, ...$matches[1]];
            // A table built under a temporary name and renamed replaces one PostgreSQL has.
            preg_match_all('/ALTER TABLE ([a-z_]+) RENAME TO/i', $source, $matches);
            $renamed = [...$renamed, ...$matches[1]];
        }

        $known = (new \ReflectionClassConstant(PostgresImporter::class, 'LATER_TABLES'))->getValue();
        $this->assertSame([], array_values(array_unique(array_diff($created, $renamed, $known))));
    }
}
