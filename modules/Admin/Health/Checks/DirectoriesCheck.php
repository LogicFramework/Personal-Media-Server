<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\PhpRuntime;
use Modules\Admin\Health\Text;
use Modules\Library\Support\MediaRoots;

/**
 * The directories PMS writes to: writable by the account that runs the check,
 * and never inside a media root.
 */
final class DirectoriesCheck implements HealthCheck
{
    private const WRITABLE_SUBDIRECTORIES = ['cache', 'logs', 'session', 'uploads'];

    /**
     * @param list<string> $mediaPaths configured media root paths
     */
    public function __construct(
        private readonly FileAccess $files,
        private readonly PhpRuntime $php,
        private readonly string $writablePath,
        private readonly string $cachePath,
        private readonly array $mediaPaths,
    ) {
    }

    public function label(): Text
    {
        return Text::of('Admin.doctor.directories.label');
    }

    public function run(): array
    {
        $results = [];

        // Root may write almost anywhere, which says nothing about the web and worker users.
        if ($this->php->userId() === 0) {
            $results[] = CheckResult::warning(Text::of('Admin.doctor.directories.account'), Text::of('Admin.doctor.directories.root'));
        }

        foreach (self::WRITABLE_SUBDIRECTORIES as $directory) {
            $results[] = $this->directory('writable/' . $directory, rtrim($this->writablePath, '/\\') . '/' . $directory);
        }

        $cache     = Text::of('Admin.doctor.directories.cache');
        $results[] = $this->cachePath === ''
            ? CheckResult::failed($cache, Text::of('Admin.doctor.directories.noCache'))
            : $this->directory($cache, $this->cachePath);

        return $results;
    }

    private function directory(Text|string $name, string $path): CheckResult
    {
        if (! $this->files->isDirectory($path)) {
            return CheckResult::failed($name, Text::of('Admin.doctor.noDirectory', [$path]));
        }

        $real = $this->files->realPath($path) ?? $path;

        foreach ($this->mediaPaths as $media) {
            if (MediaRoots::isInside($real, $this->files->realPath($media) ?? $media)) {
                return CheckResult::failed($name, Text::of('Admin.doctor.directories.insideMedia', [$path]));
            }
        }

        return $this->files->isWritable($path)
            ? CheckResult::ok($name, $path)
            : CheckResult::failed($name, Text::of('Admin.doctor.directories.notWritable', [$path]));
    }
}
