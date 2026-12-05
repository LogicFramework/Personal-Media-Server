<?php

declare(strict_types=1);

namespace Modules\Admin\Tests\Support;

use Modules\Admin\Health\FileAccess;

/**
 * A described file system, so that permissions do not depend on the account
 * that runs the tests.
 */
final class FakeFileAccess extends FileAccess
{
    /**
     * @param list<string>                $directories
     * @param list<string>                $writable
     * @param list<string>                $unreadable
     * @param array<string, list<string>> $entries     paths below a directory
     * @param array<string, string>       $links       path => where it really leads
     * @param array<string, string>       $contents    path => content of a file
     * @param array<string, float>        $spaces      path => free bytes of 100 GiB
     */
    public function __construct(
        private readonly array $directories = [],
        private readonly array $writable = [],
        private readonly array $unreadable = [],
        private readonly array $entries = [],
        private readonly array $links = [],
        private readonly array $contents = [],
        private readonly array $spaces = [],
    ) {
    }

    public function isDirectory(string $path): bool
    {
        return in_array($path, $this->directories, true);
    }

    public function isReadableDirectory(string $path): bool
    {
        return ! in_array($path, $this->unreadable, true);
    }

    public function isWritable(string $path): bool
    {
        return in_array($path, $this->writable, true);
    }

    public function entries(string $directory, int $limit): array
    {
        return array_slice($this->entries[$directory] ?? [], 0, $limit);
    }

    public function read(string $path): ?string
    {
        return $this->contents[$path] ?? null;
    }

    public function space(string $path): ?array
    {
        return isset($this->spaces[$path]) ? ['free' => $this->spaces[$path], 'total' => 107_374_182_400.0] : null;
    }

    public function realPath(string $path): string
    {
        return $this->links[$path] ?? $path;
    }
}
