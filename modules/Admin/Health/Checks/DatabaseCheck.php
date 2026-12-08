<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Closure;
use CodeIgniter\Database\BaseConnection;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;
use Throwable;

/**
 * The SQLite database: reachable, version, migrated, its file, journal mode and the room it has
 * to grow (ADR-18). Only reads.
 */
final class DatabaseCheck implements HealthCheck
{
    /** Free bytes next to the database file below which writing may fail. */
    public const LOW_SPACE = 1_073_741_824;

    private const GIB = 1_073_741_824;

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
            $version = (string) $db->query('SELECT sqlite_version() AS version')->getRow()->version;
        } catch (Throwable) {
            // Driver messages can repeat the path of the file.
            return [CheckResult::failed($this->label(), Text::of('Admin.doctor.database.unreachable'))];
        }

        $schema = Text::of('Admin.doctor.database.schema');

        return [
            CheckResult::ok($this->label(), Text::of('Admin.doctor.database.connected')),
            CheckResult::ok(Text::of('Admin.doctor.database.version'), 'SQLite ' . $version),
            $db->tableExists('jobs', false)
                ? CheckResult::ok($schema, Text::of('Admin.doctor.database.migrated'))
                : CheckResult::failed($schema, Text::of('Admin.doctor.database.notMigrated')),
            ...$this->file($db),
        ];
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
        $results[] = $free < max(self::LOW_SPACE, 2 * $size)
            ? CheckResult::warning($name, $detail)
            : CheckResult::ok($name, $detail);

        return $results;
    }
}
