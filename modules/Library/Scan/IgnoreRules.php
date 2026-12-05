<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

/**
 * What a scan leaves out (LIB-03): hidden entries, system folders, samples and
 * configured patterns.
 */
final class IgnoreRules
{
    private const SYSTEM_FOLDERS = ['@eadir', '$recycle.bin', 'system volume information', 'lost+found'];

    /** "sample", "film-sample", "sample_film"; not "The Sample (2019)". */
    private const SAMPLE_NAME = '/^sample$|^sample[._-]|[._-]sample$/i';

    /**
     * @param list<string> $patterns       Shell wildcards, matched ignoring case against a name
     *                                     or, when they contain "/", against the relative path.
     * @param int          $sampleMaxBytes Anything larger is never treated as a sample.
     */
    public function __construct(
        private readonly array $patterns = [],
        private readonly int $sampleMaxBytes = 314_572_800,
    ) {
    }

    public function ignoresFolder(string $relativePath): bool
    {
        $name = $this->name($relativePath);

        return $this->isHidden($name)
            || in_array(mb_strtolower($name), self::SYSTEM_FOLDERS, true)
            || $this->matches($relativePath, $name);
    }

    public function ignoresFile(string $relativePath, int $size): bool
    {
        $name = $this->name($relativePath);

        return $this->isHidden($name) || $this->matches($relativePath, $name) || $this->isSample($relativePath, $size);
    }

    private function isSample(string $relativePath, int $size): bool
    {
        if ($size > $this->sampleMaxBytes) {
            return false;
        }

        $segments = explode('/', $relativePath);
        $name     = (string) array_pop($segments);
        $dot      = strrpos($name, '.');

        if (preg_match(self::SAMPLE_NAME, $dot === false ? $name : substr($name, 0, $dot)) === 1) {
            return true;
        }

        return array_intersect(array_map(mb_strtolower(...), $segments), ['sample', 'samples']) !== [];
    }

    private function matches(string $relativePath, string $name): bool
    {
        foreach ($this->patterns as $pattern) {
            if (fnmatch($pattern, str_contains($pattern, '/') ? $relativePath : $name, FNM_CASEFOLD)) {
                return true;
            }
        }

        return false;
    }

    private function isHidden(string $name): bool
    {
        return str_starts_with($name, '.');
    }

    // basename() depends on the locale and mangles non-ASCII names.
    private function name(string $relativePath): string
    {
        $slash = strrpos($relativePath, '/');

        return $slash === false ? $relativePath : substr($relativePath, $slash + 1);
    }
}
