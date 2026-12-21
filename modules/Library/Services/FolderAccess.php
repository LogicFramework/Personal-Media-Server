<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Closure;
use Modules\Identity\Services\AccountService;
use Modules\Library\Repositories\AccessRepository;
use Modules\Library\Repositories\LibraryRepository;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Support\ResolvedFolder;
use Modules\Library\Support\RootProblem;

/**
 * Which folders below the media roots an account may use, and what the folder picker shows.
 * An administrator may use every folder; anyone else only those granted to them (FolderGrant),
 * as stored and as they resolve now, so a link cannot lead out of a granted folder.
 */
class FolderAccess
{
    /** Most sub-folders offered at once by the folder picker. */
    public const BROWSE_LIMIT = 500;

    /** Longest folder path looked up, in bytes: what Linux accepts as one path. */
    private const MAX_PATH = 4096;

    public function __construct(
        private readonly AccessRepository $access,
        private readonly LibraryRepository $libraries,
        private readonly MediaRoots $roots,
        private readonly AccountService $accounts,
    ) {
    }

    /** Whether pms.mediaRoots names at least one usable entry. */
    public function hasMediaRoots(): bool
    {
        return $this->roots->keys() !== [];
    }

    /**
     * Where the folder picker starts: the granted folders of an account, or
     * every media root when it is not restricted.
     *
     * @return list<array{root: string, path: string}>
     */
    public function startingPoints(?int $restrictedTo): array
    {
        if ($restrictedTo === null) {
            return array_map(static fn (string $key): array => ['root' => $key, 'path' => ''], $this->roots->keys());
        }

        // A stored path that is not text can neither be opened nor sent to anyone.
        $grants = array_filter(
            $this->access->grants($restrictedTo),
            static fn (FolderGrant $g): bool => mb_check_encoding($g->relativePath, 'UTF-8'),
        );

        return array_values(array_map(
            static fn (FolderGrant $g): array => ['root' => $g->rootKey, 'path' => $g->relativePath],
            $grants,
        ));
    }

    /**
     * What the folder picker shows. With an empty root and exactly one place to
     * start, that one is opened, and `folder` is null if it cannot be.
     *
     * @param int|null $restrictedTo the account whose grants limit the folders
     *
     * @return array{starts: list<array{root: string, path: string}>, folder: array{root: string, path: string, parent: string|null, children: list<string>}|null, hasRoots: bool}
     *
     * @throws LibraryException when the folder asked for by name is refused
     */
    public function picker(?int $restrictedTo, string $rootKey, string $path): array
    {
        $starts = $this->startingPoints($restrictedTo);
        $folder = null;

        // With one place to start there is nothing to choose.
        $opened = $rootKey === '' && count($starts) === 1;

        if ($opened) {
            ['root' => $rootKey, 'path' => $path] = $starts[0];
        }

        if ($rootKey !== '') {
            try {
                $folder = $this->browse($restrictedTo, $rootKey, $path);
            } catch (LibraryException $e) {
                if (! $opened) {
                    throw $e;
                }
            }
        }

        return ['starts' => $starts, 'folder' => $folder, 'hasRoots' => $this->hasMediaRoots()];
    }

    /**
     * The sub-folders of a folder the picker may show. Only lists directories.
     *
     * @return array{root: string, path: string, parent: string|null, children: list<string>}
     *
     * @throws LibraryException
     */
    public function browse(?int $restrictedTo, string $rootKey, string $path): array
    {
        $folder  = $this->allowedFolder($restrictedTo, $rootKey, $path);
        $entries = @is_readable($folder->path) ? @scandir($folder->path) : false;

        if ($entries === false) {
            throw new LibraryException($folder->relativePath === '' ? RootProblem::Unreadable->value : 'folderUnreadable');
        }

        $children = [];

        foreach ($entries as $name) {
            if (str_starts_with($name, '.') || ! mb_check_encoding($name, 'UTF-8')) {
                continue;
            }

            $child = ltrim($folder->relativePath . '/' . $name, '/');

            // A link may lead elsewhere: offer it only if what it leads to is allowed too.
            if ($this->isAllowed($restrictedTo, $folder->rootKey, $child)) {
                $children[] = $child;

                if (count($children) >= self::BROWSE_LIMIT) {
                    break;
                }
            }
        }

        $parent = null;

        if ($folder->relativePath !== '') {
            $above  = str_contains($folder->relativePath, '/') ? dirname($folder->relativePath) : '';
            $parent = $this->isAllowed($restrictedTo, $folder->rootKey, $above) ? $above : null;
        }

        return ['root' => $folder->rootKey, 'path' => $folder->relativePath, 'parent' => $parent, 'children' => $children];
    }

    /**
     * The account whose grants limit the folders of a library; null when none do
     * (a server library, or one owned by an administrator).
     */
    public function restrictedOwner(Library $library): ?int
    {
        return $library->ownerUserId === null || $this->accounts->isAdmin($library->ownerUserId) ? null : $library->ownerUserId;
    }

    /**
     * A folder of a library may be used only while the owner whose grants limit
     * it still has it, both as stored and as it resolves now. An unavailable
     * disk is not a lost permission.
     *
     * @throws LibraryException "notGranted"
     */
    public function assertFolderGranted(Library $library, string $rootKey, string $relativePath): void
    {
        $owner = $this->restrictedOwner($library);

        if ($owner === null) {
            return;
        }

        $grants  = $this->access->grants($owner);
        $covered = static fn (string $key, string $relative): bool => array_filter(
            $grants,
            static fn (FolderGrant $g): bool => $g->covers($key, $relative),
        ) !== [];
        $resolved = $this->roots->resolveFolder($rootKey, $relativePath);

        if (! $covered($rootKey, $relativePath) || ($resolved !== null && ! $covered($resolved->rootKey, $resolved->relativePath))) {
            throw new LibraryException('notGranted');
        }
    }

    public function foldersGranted(Library $library): bool
    {
        $owner = $this->restrictedOwner($library);

        if ($owner === null) {
            return true;
        }

        $grants = $this->access->grants($owner);

        foreach ($this->libraries->folders($library->id) as $folder) {
            if (array_filter($grants, static fn (FolderGrant $g): bool => $g->covers($folder->rootKey, $folder->relativePath)) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws LibraryException
     */
    public function assertFoldersGranted(Library $library): void
    {
        if (! $this->foldersGranted($library)) {
            throw new LibraryException('notGranted');
        }
    }

    /**
     * A real folder below a media root that the restriction allows. Links are
     * resolved before the comparison, so one cannot lead out of a granted folder.
     *
     * @throws LibraryException
     */
    public function allowedFolder(?int $restrictedTo, string $rootKey, string $path): ResolvedFolder
    {
        // Before anything is read: every part of a path is looked up on disk.
        if (strlen($path) > self::MAX_PATH) {
            throw new LibraryException('folder');
        }

        if ($restrictedTo === null) {
            return $this->resolve($rootKey, $path);
        }

        $grants  = $this->access->grants($restrictedTo);
        $covered = static fn (string $key, string $relative): bool => array_filter(
            $grants,
            static fn (FolderGrant $g): bool => $g->covers($key, $relative),
        ) !== [];

        try {
            $folder = $this->resolve($rootKey, $path);
        } catch (LibraryException $e) {
            // Outside the granted folders, do not even say whether something exists.
            $asked    = trim($path, '/');
            $segments = explode('/', $asked);
            $within   = $covered($rootKey, $asked) && ! in_array('..', $segments, true)
                && ! $this->leaves($rootKey, $segments, $covered);

            throw $within ? $e : new LibraryException('notGranted');
        }

        return $covered($folder->rootKey, $folder->relativePath) ? $folder : throw new LibraryException('notGranted');
    }

    private function isAllowed(?int $restrictedTo, string $rootKey, string $path): bool
    {
        try {
            $this->allowedFolder($restrictedTo, $rootKey, $path);

            return true;
        } catch (LibraryException) {
            return false;
        }
    }

    /**
     * Whether a link on the way to a folder does not provably stay in the
     * granted folders. What lies behind such a link may not be told apart.
     *
     * @param list<string>                  $segments of the path asked for
     * @param Closure(string, string): bool $covered
     */
    private function leaves(string $rootKey, array $segments, Closure $covered): bool
    {
        $prefix = '';

        foreach ($segments as $segment) {
            $prefix = ltrim($prefix . '/' . $segment, '/');
            $path   = $this->roots->configuredPath($rootKey, $prefix);

            if ($path === null) {
                break;
            }

            // Suppressed: outside open_basedir these warn, which would end the request.
            if (! @is_link($path)) {
                // Nothing lies below what does not exist.
                if (! @file_exists($path)) {
                    break;
                }

                continue;
            }

            $target = $this->roots->resolveFolder($rootKey, $prefix);

            if ($target === null || ! $covered($target->rootKey, $target->relativePath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws LibraryException
     */
    private function resolve(string $rootKey, string $path): ResolvedFolder
    {
        $folder = $this->roots->resolveFolder($rootKey, trim($path, '/'))
            ?? throw new LibraryException($this->roots->rootProblem($rootKey)->value ?? 'folder');

        // A name that is not text cannot be stored or sent to anyone.
        return mb_check_encoding($folder->relativePath, 'UTF-8') ? $folder : throw new LibraryException('folder');
    }
}
