<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use CodeIgniter\Events\Events;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\PushResult;
use Modules\Library\Events\LibraryChanges;
use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Repositories\LibraryRepository;
use Modules\Library\Repositories\MediaFileRepository;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Support\MediaRoots;

/**
 * Operations on libraries (LIB-01/02/06/09). It trusts its caller: the command
 * line, scheduled jobs, or LibraryAccess for requests from an account.
 * Nothing here writes to a media
 * folder: only catalog entries are ever removed.
 */
class LibraryService
{
    public const MIN_SCAN_INTERVAL = 5;
    public const MAX_SCAN_INTERVAL = 525_600;

    public function __construct(
        private readonly LibraryRepository $libraries,
        private readonly MediaFileRepository $files,
        private readonly MediaRoots $roots,
        private readonly JobQueue $queue,
    ) {
    }

    /**
     * @return list<Library>
     */
    public function all(): array
    {
        return $this->libraries->all();
    }

    /**
     * @return list<LibraryFolder>
     */
    public function folders(int $libraryId): array
    {
        return $this->libraries->folders($libraryId);
    }

    /**
     * @throws LibraryException
     */
    public function get(int $libraryId): Library
    {
        return $this->libraries->find($libraryId) ?? throw new LibraryException('unknownLibrary');
    }

    /**
     * @param int|null $scanIntervalMinutes null for manual scans only
     * @param int|null $ownerUserId         null for a server library
     *
     * @throws LibraryException
     */
    public function create(string $name, LibraryKind $kind, ?int $scanIntervalMinutes = null, ?int $ownerUserId = null): Library
    {
        $name = $this->checked($name, $scanIntervalMinutes, $ownerUserId);

        return $this->get($this->libraries->insert($name, $kind, $scanIntervalMinutes, $ownerUserId));
    }

    /**
     * @throws LibraryException
     */
    public function update(int $libraryId, string $name, ?int $scanIntervalMinutes, bool $enabled): void
    {
        $library = $this->get($libraryId);
        $name    = $this->checked($name, $scanIntervalMinutes, $library->ownerUserId, $libraryId);
        $this->libraries->update($libraryId, $name, $scanIntervalMinutes, $enabled);
    }

    /**
     * Changes what a library holds and reads every file again, since the kind decides
     * how a name is read. Refused while the library is disabled or being scanned:
     * the full scan could then not be queued.
     *
     * @throws LibraryException
     */
    public function changeKind(int $libraryId, LibraryKind $kind): PushResult
    {
        if (! $this->get($libraryId)->enabled) {
            throw new LibraryException('disabled');
        }

        if ($this->queue->isActive(ScanLibraryJob::TYPE . ':' . $libraryId)) {
            throw new LibraryException('scanActive');
        }

        $this->libraries->updateKind($libraryId, $kind);

        return $this->requestScan($libraryId, ScanKind::Full);
    }

    /**
     * Adds a folder below an allow-listed media root. It is stored with all
     * symbolic links resolved, and may not overlap any other library folder.
     *
     * @param string $relativePath "/" separated; empty for the whole root.
     *
     * @throws LibraryException
     */
    public function addFolder(int $libraryId, string $rootKey, string $relativePath): LibraryFolder
    {
        $this->get($libraryId);

        if (! $this->roots->has($rootKey)) {
            throw new LibraryException('unknownRoot');
        }

        $folder = $this->roots->resolveFolder($rootKey, rtrim($relativePath, '/'));

        if ($folder === null || ! @is_readable($folder->path)) {
            throw new LibraryException($this->roots->rootProblem($rootKey)->value ?? 'folder');
        }

        if (! mb_check_encoding($folder->relativePath, 'UTF-8')) {
            throw new LibraryException('folder');
        }

        return $this->libraries->transaction(function () use ($libraryId, $folder): LibraryFolder {
            foreach ($this->libraries->folders() as $other) {
                $path = $this->roots->resolveFolder($other->rootKey, $other->relativePath)?->path
                    ?? $this->roots->configuredPath($other->rootKey, $other->relativePath);

                if (($other->rootKey === $folder->rootKey && $other->relativePath === $folder->relativePath)
                    || ($path !== null && (MediaRoots::isInside($path, $folder->path) || MediaRoots::isInside($folder->path, $path)))) {
                    throw new LibraryException('overlap');
                }
            }

            $id = $this->libraries->insertFolder($libraryId, $folder->rootKey, $folder->relativePath);

            return $this->libraries->findFolder($id);
        });
    }

    /**
     * @param bool $deleteEntries Also delete the catalog entries of the folder's files.
     *                            Without it a folder that has entries is kept.
     *
     * @throws LibraryException
     */
    public function removeFolder(int $folderId, bool $deleteEntries = false): void
    {
        $folder = $this->libraries->findFolder($folderId) ?? throw new LibraryException('unknownFolder');

        $removed = $this->libraries->transaction(function () use ($folder, $deleteEntries): array {
            $removed = $this->emptyFolder($folder->id, $deleteEntries);
            $this->libraries->deleteFolder($folder->id);

            return $removed;
        });

        $this->announceRemoved($folder->libraryId, $removed);
    }

    /**
     * @param bool $deleteEntries as for removeFolder()
     *
     * @throws LibraryException
     */
    public function delete(int $libraryId, bool $deleteEntries = false): void
    {
        $this->get($libraryId);

        $removed = $this->libraries->transaction(function () use ($libraryId, $deleteEntries): array {
            $removed = [];

            foreach ($this->libraries->folders($libraryId) as $folder) {
                array_push($removed, ...$this->emptyFolder($folder->id, $deleteEntries));
                $this->libraries->deleteFolder($folder->id);
            }

            $this->libraries->delete($libraryId);

            return $removed;
        });

        $this->announceRemoved($libraryId, $removed);
    }

    /**
     * Removes the catalog entries of files marked missing (LIB-06).
     *
     * @return int number of entries removed
     *
     * @throws LibraryException
     */
    public function purgeMissing(int $libraryId): int
    {
        $this->get($libraryId);
        $removed = $this->files->purgeMissing($libraryId);
        $this->announceRemoved($libraryId, $removed);

        return count($removed);
    }

    /**
     * Queues a scan. While one is queued or running for the library, no other is added.
     *
     * @param list<int> $acceptEmpty see LibraryScanner::scan()
     *
     * @throws LibraryException
     */
    public function requestScan(int $libraryId, ScanKind $kind = ScanKind::Incremental, array $acceptEmpty = []): PushResult
    {
        if (! $this->get($libraryId)->enabled) {
            throw new LibraryException('disabled');
        }

        $acceptEmpty = array_values(array_unique($acceptEmpty));
        $folders     = array_map(static fn (LibraryFolder $folder): int => $folder->id, $this->libraries->folders($libraryId));

        if (array_diff($acceptEmpty, $folders) !== []) {
            throw new LibraryException('unknownFolder');
        }

        return $this->queue->push(
            ScanLibraryJob::TYPE,
            ['library_id' => $libraryId, 'kind' => $kind->value, 'accept_empty' => $acceptEmpty],
            dedupeKey: ScanLibraryJob::TYPE . ':' . $libraryId,
        );
    }

    /**
     * Queues a scan of every library whose interval has passed (LIB-09).
     *
     * @return list<int> ids of the libraries queued
     */
    public function enqueueDueScans(): array
    {
        $queued = [];

        foreach ($this->libraries->dueForScan() as $libraryId) {
            if ($this->requestScan($libraryId)->created) {
                $queued[] = $libraryId;
            }
        }

        return $queued;
    }

    /**
     * @return string the name, trimmed
     *
     * @throws LibraryException
     */
    private function checked(string $name, ?int $scanIntervalMinutes, ?int $ownerUserId, int $exceptId = 0): string
    {
        $name = trim($name);

        if (! mb_check_encoding($name, 'UTF-8') || $name === '' || mb_strlen($name) > 100 || preg_match('/\p{Cc}/u', $name) === 1) {
            throw new LibraryException('name');
        }

        if ($scanIntervalMinutes !== null && ($scanIntervalMinutes < self::MIN_SCAN_INTERVAL || $scanIntervalMinutes > self::MAX_SCAN_INTERVAL)) {
            throw new LibraryException('interval');
        }

        if ($this->libraries->nameExists($name, $ownerUserId, $exceptId)) {
            throw new LibraryException('nameTaken');
        }

        return $name;
    }

    /**
     * @return list<int> ids of the entries deleted
     *
     * @throws LibraryException
     */
    private function emptyFolder(int $folderId, bool $deleteEntries): array
    {
        if ($deleteEntries) {
            return $this->files->deleteInFolder($folderId);
        }

        if ($this->files->countInFolder($folderId) > 0) {
            throw new LibraryException('folderHasEntries');
        }

        return [];
    }

    /**
     * @param list<int> $ids
     */
    private function announceRemoved(int $libraryId, array $ids): void
    {
        if ($ids !== []) {
            Events::trigger(LibraryChanges::EVENT, new LibraryChanges($libraryId, removed: $ids));
        }
    }
}
