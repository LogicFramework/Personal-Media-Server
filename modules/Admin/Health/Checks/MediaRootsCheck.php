<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;
use Modules\Library\Support\MediaRoots;

/**
 * Every media root can be read and cannot be written. Writability is asked,
 * never tried, and only for the root and its first entries.
 */
final class MediaRootsCheck implements HealthCheck
{
    public const MAX_ENTRIES = 200;

    /**
     * @param string $configured the pms.mediaRoots setting
     */
    public function __construct(
        private readonly FileAccess $files,
        private readonly string $configured,
    ) {
    }

    public function label(): Text
    {
        return Text::of('Admin.doctor.media.label');
    }

    public function run(): array
    {
        $roots   = new MediaRoots($this->configured);
        $keys    = array_map(strval(...), $roots->keys());
        $results = [];

        // MediaRoots silently leaves out what it cannot use.
        $ignored = count(array_filter(array_map(trim(...), explode(',', $this->configured)))) - count($keys);

        if ($ignored > 0) {
            $results[] = CheckResult::failed($this->label(), Text::of('Admin.doctor.media.ignored', [(string) $ignored]));
        }

        if ($keys === []) {
            $results[] = CheckResult::failed($this->label(), Text::of('Admin.doctor.media.none'));
        }

        foreach ($keys as $key) {
            $results[] = $this->root($key, (string) $roots->configuredPath($key, ''));
        }

        return $results;
    }

    private function root(string $key, string $path): CheckResult
    {
        $name = Text::of('Admin.doctor.media.root', [$key]);

        if (! $this->files->isDirectory($path)) {
            return CheckResult::failed($name, Text::of('Admin.doctor.noDirectory', [$path]));
        }

        if (! $this->files->isReadableDirectory($path)) {
            return CheckResult::failed($name, Text::of('Admin.doctor.media.notReadable', [$path]));
        }

        foreach ([$path, ...$this->files->entries($path, self::MAX_ENTRIES)] as $candidate) {
            if ($this->files->isWritable($candidate)) {
                return CheckResult::failed($name, Text::of('Admin.doctor.media.writable', [$candidate]));
            }
        }

        return CheckResult::ok($name, Text::of('Admin.doctor.media.readOnly', [$path]));
    }
}
