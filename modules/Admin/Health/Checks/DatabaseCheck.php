<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use App\Database\SqliteBaseline;
use Closure;
use CodeIgniter\Database\BaseConnection;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;
use Throwable;

/**
 * The database: reachable, version, migrated. SQLite adds its file, journal mode and free
 * space; PostgreSQL (until T10.9) the extensions of docs/DATABASE.md. Only reads.
 */
final class DatabaseCheck implements HealthCheck
{
    public const EXPECTED_MAJOR = 18;

    /** Free bytes next to the database file below which writing may fail. */
    public const SQLITE_LOW_SPACE = 1_073_741_824;

    private const GIB = 1_073_741_824;

    private const EXTENSIONS = ['pg_trgm', 'unaccent'];

    /**
     * @param Closure(): BaseConnection $connect
     */
    public function __construct(private readonly Closure $connect)
    {
    }

    public function label(): Text
    {
        return Text::of('Admin.doctor.database.connection');
    }

    public function run(): array
    {
        try {
            $db = ($this->connect)();
            $db->initialize();
            $sqlite  = SqliteBaseline::isSqlite($db);
            $version = $sqlite
                ? (string) $db->query('SELECT sqlite_version() AS v')->getRow()->v
                : (string) $db->query('SHOW server_version')->getRow()->server_version;
        } catch (Throwable) {
            // Driver messages can repeat the connection settings.
            return [CheckResult::failed($this->label(), Text::of('Admin.doctor.database.unreachable'))];
        }

        $name    = Text::of('Admin.doctor.database.version');
        $schema  = Text::of('Admin.doctor.database.schema');
        $results = [
            CheckResult::ok($this->label(), Text::of('Admin.doctor.database.connected')),
            $sqlite || (int) $version >= self::EXPECTED_MAJOR
                ? CheckResult::ok($name, ($sqlite ? 'SQLite ' : 'PostgreSQL ') . $version)
                : CheckResult::warning($name, Text::of('Admin.doctor.database.oldVersion', [$version, (string) self::EXPECTED_MAJOR])),
            $db->tableExists('jobs', false)
                ? CheckResult::ok($schema, Text::of('Admin.doctor.database.migrated'))
                : CheckResult::failed($schema, Text::of('Admin.doctor.database.notMigrated')),
        ];

        if ($sqlite) {
            return [...$results, ...$this->file($db)];
        }

        foreach (self::EXTENSIONS as $extension) {
            $results[] = $this->extension($db, $extension);
        }

        return $results;
    }

    /**
     * The database file, its journal mode and the room it has to grow (the write-ahead log
     * and a backup copy need as much as the file itself).
     *
     * @return list<CheckResult>
     */
    private function file(BaseConnection $db): array
    {
        $path    = (string) $db->getDatabase();
        $mode    = strtolower((string) $db->query('PRAGMA journal_mode')->getRow()->journal_mode);
        $size    = is_file($path) ? (int) filesize($path) : 0;
        $results = [
            CheckResult::ok(Text::of('Admin.doctor.database.file'), Text::of('Admin.doctor.database.fileSize', [number_format($size / 1_048_576, 1, '.', '')])),
            $mode === 'wal'
                ? CheckResult::ok(Text::of('Admin.doctor.database.journal'), 'WAL')
                : CheckResult::warning(Text::of('Admin.doctor.database.journal'), Text::of('Admin.doctor.database.notWal', [$mode])),
        ];

        $free = $path !== '' && is_dir(dirname($path)) ? @disk_free_space(dirname($path)) : false;
        $name = Text::of('Admin.doctor.database.space');

        if ($free === false) {
            $results[] = CheckResult::warning($name, Text::of('Admin.doctor.database.spaceUnknown'));

            return $results;
        }

        $detail    = Text::of('Admin.doctor.database.spaceFree', [number_format($free / self::GIB, 1, '.', '')]);
        $results[] = $free < max(self::SQLITE_LOW_SPACE, 2 * $size)
            ? CheckResult::warning($name, $detail)
            : CheckResult::ok($name, $detail);

        return $results;
    }

    private function extension(BaseConnection $db, string $extension): CheckResult
    {
        $name = Text::of('Admin.doctor.database.extension', [$extension]);
        $row  = $db->query(
            'SELECT installed_version FROM pg_available_extensions WHERE name = ?',
            [$extension],
        )->getRowArray();

        if ($row === null) {
            return CheckResult::failed($name, Text::of('Admin.doctor.database.unavailable'));
        }

        return $row['installed_version'] === null
            ? CheckResult::warning($name, Text::of('Admin.doctor.database.notCreated', [$extension]))
            : CheckResult::ok($name, (string) $row['installed_version']);
    }
}
