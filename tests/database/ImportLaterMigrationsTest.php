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
}
