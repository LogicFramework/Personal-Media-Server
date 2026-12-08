<?php

declare(strict_types=1);

namespace Modules\Admin\Commands;

use App\Database\Import\PostgresImporter;
use App\Database\SqliteBaseline;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Throwable;

/**
 * Copies the PostgreSQL database that is configured as the default connection into a new SQLite
 * file (ADR-18, T10.8). PostgreSQL is only read; the file must not exist yet. Used once, then
 * removed together with PostgreSQL.
 */
class ImportPostgres extends BaseCommand
{
    protected $group       = 'PMS';
    protected $name        = 'pms:import-postgres';
    protected $description = 'Copies the PostgreSQL database into a new SQLite file.';
    protected $usage       = 'pms:import-postgres <sqlite-file>';
    protected $arguments   = ['sqlite-file' => 'Absolute path of the SQLite file to create'];

    public function run(array $params): int
    {
        $path = (string) ($params[0] ?? '');

        if ($path === '' || ! str_starts_with($path, '/') && preg_match('~^[A-Za-z]:[\\\\/]~', $path) !== 1) {
            CLI::error(lang('Admin.import.needPath'));

            return EXIT_USER_INPUT;
        }

        if (file_exists($path)) {
            CLI::error(lang('Admin.import.exists', [$path]));

            return EXIT_ERROR;
        }

        $source = Database::connect();

        if (SqliteBaseline::isSqlite($source)) {
            CLI::error(lang('Admin.import.notPostgres'));

            return EXIT_ERROR;
        }

        try {
            $source->initialize();
        } catch (Throwable) {
            // Driver messages can repeat the connection settings.
            CLI::error(lang('Admin.import.unreachable'));

            return EXIT_ERROR;
        }

        CLI::write(lang('Admin.import.migrating', [$path]));

        if (! $this->migrate($path)) {
            @unlink($path);
            CLI::error(lang('Admin.import.migrateFailed'));

            return EXIT_ERROR;
        }

        $target = Database::connect(['database' => $path] + config(Database::class)->sqlite, false);

        try {
            $report = (new PostgresImporter())->run($source, $target);
        } catch (Throwable $e) {
            $target->close();
            // The half-filled file would only mislead; PostgreSQL was not changed.
            foreach ([$path, "{$path}-wal", "{$path}-shm"] as $file) {
                @unlink($file);
            }

            CLI::error(lang('Admin.import.failed', [$e->getMessage()]));

            return EXIT_ERROR;
        }

        foreach ($report as $line) {
            CLI::write(str_pad($line->table, 36) . ($line->skipped ? lang('Admin.import.skipped') : lang('Admin.import.rows', [(string) $line->copied])));
        }

        $target->close();
        CLI::write(lang('Admin.import.done', [$path]));

        return EXIT_SUCCESS;
    }

    /** Creates the schema in the new file with the application's own migrations, in a process of their own. */
    private function migrate(string $path): bool
    {
        $environment = array_merge(getenv(), [
            'CI_ENVIRONMENT'             => 'development',
            'database_default_DBDriver'  => 'App\Database\Sqlite',
            'database_default_database'  => $path,
        ]);

        $process = proc_open(
            [PHP_BINARY, ROOTPATH . 'spark', 'migrate', '--all', '--no-header'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            ROOTPATH,
            $environment,
        );

        if (! is_resource($process)) {
            return false;
        }

        stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0;
    }
}
