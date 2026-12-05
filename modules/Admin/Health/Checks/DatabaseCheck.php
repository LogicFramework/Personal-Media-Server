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
 * PostgreSQL: reachable, version, migrated, and the extensions of
 * docs/DATABASE.md. Only reads.
 */
final class DatabaseCheck implements HealthCheck
{
    public const EXPECTED_MAJOR = 18;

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
            $version = (string) $db->query('SHOW server_version')->getRow()->server_version;
        } catch (Throwable) {
            // Driver messages can repeat the connection settings.
            return [CheckResult::failed($this->label(), Text::of('Admin.doctor.database.unreachable'))];
        }

        $name    = Text::of('Admin.doctor.database.version');
        $schema  = Text::of('Admin.doctor.database.schema');
        $results = [
            CheckResult::ok($this->label(), Text::of('Admin.doctor.database.connected')),
            (int) $version >= self::EXPECTED_MAJOR
                ? CheckResult::ok($name, 'PostgreSQL ' . $version)
                : CheckResult::warning($name, Text::of('Admin.doctor.database.oldVersion', [$version, (string) self::EXPECTED_MAJOR])),
            $db->tableExists('jobs', false)
                ? CheckResult::ok($schema, Text::of('Admin.doctor.database.migrated'))
                : CheckResult::failed($schema, Text::of('Admin.doctor.database.notMigrated')),
        ];

        foreach (self::EXTENSIONS as $extension) {
            $results[] = $this->extension($db, $extension);
        }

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
