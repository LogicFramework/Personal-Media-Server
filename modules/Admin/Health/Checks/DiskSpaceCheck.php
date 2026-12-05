<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;

/**
 * Room left where PMS writes: the logs and uploads, and the cache of streams,
 * subtitles and artwork.
 */
final class DiskSpaceCheck implements HealthCheck
{
    public const WARNING_BYTES = 5_368_709_120;
    public const FAILURE_BYTES = 1_073_741_824;

    private const GIB = 1_073_741_824;

    public function __construct(
        private readonly FileAccess $files,
        private readonly string $writablePath,
        private readonly string $cachePath,
    ) {
    }

    public function label(): Text
    {
        return Text::of('Admin.doctor.disk.label');
    }

    public function run(): array
    {
        $results = [$this->space(Text::of('Admin.doctor.disk.writable'), $this->writablePath)];

        // A missing cache path is already reported with the directories.
        if ($this->cachePath !== '' && $this->files->isDirectory($this->cachePath)) {
            $results[] = $this->space(Text::of('Admin.doctor.disk.cache'), $this->cachePath);
        }

        return $results;
    }

    private function space(Text $name, string $path): CheckResult
    {
        $space = $this->files->space($path);

        if ($space === null) {
            return CheckResult::warning($name, Text::of('Admin.doctor.disk.unknown', [$path]));
        }

        $detail = Text::of('Admin.doctor.disk.free', [
            number_format($space['free'] / self::GIB, 1, '.', ''),
            number_format($space['total'] / self::GIB, 1, '.', ''),
        ]);

        return match (true) {
            $space['free'] < self::FAILURE_BYTES => CheckResult::failed($name, $detail),
            $space['free'] < self::WARNING_BYTES => CheckResult::warning($name, $detail),
            default                              => CheckResult::ok($name, $detail),
        };
    }
}
