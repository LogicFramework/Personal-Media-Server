<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Identity\Services\AuditLog;
use Modules\Jobs\Services\JobQueue;
use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Repositories\AccessRepository;
use Modules\Library\Repositories\LibraryRepository;
use Modules\Library\Repositories\MediaFileRepository;

/**
 * What a signed-in account may do with libraries. Every request from the web
 * goes through here; LibraryService itself trusts its caller.
 *
 * An account sees its own libraries and those shared with it; only the owner
 * and administrators change one. The library of an account that is not an
 * administrator holds only folders inside those granted to that account
 * (FolderAccess). Sharing is LibrarySharing, giving folders FolderGrants.
 */
class LibraryAccess
{
    /** File names shown on one page of a library. */
    public const LISTING_LIMIT = 100;

    public function __construct(
        private readonly LibraryService $service,
        private readonly LibraryRepository $libraries,
        private readonly MediaFileRepository $files,
        private readonly AccessRepository $access,
        private readonly FolderAccess $folders,
        private readonly AuditLog $audit,
        private readonly JobQueue $queue,
        private readonly FileGate $gate = new ClosedGate(),
    ) {
    }

    /**
     * @return list<Library>
     */
    public function visible(Actor $actor): array
    {
        return $actor->isAdmin ? $this->libraries->all() : $this->access->visibleTo($actor->userId);
    }

    /**
     * Single movies, series and collections the account was given on top of whole libraries.
     * Administrators see everything and have none.
     *
     * @return list<array{scope: string, id: int}>
     */
    public function titleScopes(Actor $actor): array
    {
        return $actor->isAdmin ? [] : $this->access->titleScopes($actor->userId);
    }

    /**
     * The highest age rating the account may see (PRO-05), asked on every request like the
     * libraries. Administrators are never limited.
     */
    public function ageLimit(Actor $actor): ?AgeLimit
    {
        $row = $actor->isAdmin ? null : $this->access->ageLimit($actor->userId);

        return $row === null ? null : new AgeLimit($row['max_age'], $row['allow_unrated']);
    }

    /**
     * The files of a list an account may play as far as its age limit goes; all without one.
     *
     * @param list<int> $fileIds
     *
     * @return list<int>
     */
    public function withinAgeLimit(Actor $actor, array $fileIds): array
    {
        $limit = $this->ageLimit($actor);

        return $limit === null || $fileIds === [] ? $fileIds : $this->gate->allowed($limit, $fileIds);
    }

    /**
     * @throws LibraryException "unknownLibrary" also for one the account may not see
     */
    public function view(Actor $actor, int $libraryId): Library
    {
        foreach ($this->visible($actor) as $library) {
            if ($library->id === $libraryId) {
                return $library;
            }
        }

        throw new LibraryException('unknownLibrary');
    }

    /**
     * The library of a file the account may play from: one it sees, or one it does not, when
     * grants of single movies, series and collections give every title the file plays (PRO-04).
     * The catalog decides which titles those are, as it does for lists and title pages.
     *
     * @throws LibraryException "unknownLibrary" for any other
     */
    public function viewForFile(Actor $actor, int $libraryId, int $fileId): Library
    {
        try {
            return $this->view($actor, $libraryId);
        } catch (LibraryException $e) {
            $scopes = $this->titleScopes($actor);

            if ($scopes === [] || $this->gate->granted($scopes, [$fileId]) === []) {
                throw $e;
            }

            return $this->libraries->find($libraryId) ?? throw $e;
        }
    }

    public function canManage(Actor $actor, Library $library): bool
    {
        return $actor->isAdmin || $library->ownerUserId === $actor->userId;
    }

    /**
     * @throws LibraryException
     */
    public function manage(Actor $actor, int $libraryId): Library
    {
        $library = $this->view($actor, $libraryId);

        return $this->canManage($actor, $library) ? $library : throw new LibraryException('forbidden');
    }

    public function canCreate(Actor $actor): bool
    {
        return $actor->isAdmin || $this->access->grants($actor->userId) !== [];
    }

    /**
     * A new library of the acting account, with its first folder, or nothing.
     *
     * @throws LibraryException
     */
    public function create(Actor $actor, string $name, LibraryKind $kind, ?int $interval, string $rootKey, string $path): Library
    {
        $folder = $this->folders->allowedFolder($actor->isAdmin ? null : $actor->userId, $rootKey, $path);

        $library = $this->libraries->transaction(function () use ($actor, $name, $kind, $interval, $folder): Library {
            $library = $this->service->create($name, $kind, $interval, $actor->userId);
            $this->service->addFolder($library->id, $folder->rootKey, $folder->relativePath);

            return $library;
        });

        $this->record('library.created', $actor, ['library_id' => $library->id]);

        return $library;
    }

    /**
     * A new library, with its first scan asked for.
     *
     * @return array{library: Library, scanning: bool} scanning is false when the scan was
     *                                                 refused; the library exists anyway
     *
     * @throws LibraryException when no library was created
     */
    public function createAndScan(Actor $actor, string $name, LibraryKind $kind, ?int $interval, string $rootKey, string $path): array
    {
        $library = $this->create($actor, $name, $kind, $interval, $rootKey, $path);

        try {
            $this->scan($actor, $library->id);
        } catch (LibraryException) {
            return ['library' => $library, 'scanning' => false];
        }

        return ['library' => $library, 'scanning' => true];
    }

    /**
     * A new folder, with a scan of the library asked for, so that its files show up without
     * pressing Scan.
     *
     * @return array{folder: LibraryFolder, scanning: bool} scanning is false when no scan was
     *                                                     queued (a disabled library); the folder
     *                                                     is added anyway
     *
     * @throws LibraryException when the folder was not added
     */
    public function addFolderAndScan(Actor $actor, int $libraryId, string $rootKey, string $path): array
    {
        $folder = $this->addFolder($actor, $libraryId, $rootKey, $path);

        try {
            $this->scan($actor, $libraryId);
        } catch (LibraryException) {
            return ['folder' => $folder, 'scanning' => false];
        }

        return ['folder' => $folder, 'scanning' => true];
    }

    /**
     * Where a visible library is listed for an account: "own", "shared" or, for
     * an administrator, "server".
     */
    public function groupOf(Actor $actor, Library $library): string
    {
        return match (true) {
            $library->ownerUserId === $actor->userId        => 'own',
            $library->ownerUserId === null && $actor->isAdmin => 'server',
            default                                           => 'shared',
        };
    }

    /**
     * @throws LibraryException
     */
    public function update(Actor $actor, int $libraryId, string $name, ?int $interval, bool $enabled): void
    {
        $library = $this->manage($actor, $libraryId);

        if ($enabled) {
            $this->folders->assertFoldersGranted($library);
        }

        $this->service->update($libraryId, $name, $interval, $enabled);
    }

    /**
     * @throws LibraryException
     */
    public function addFolder(Actor $actor, int $libraryId, string $rootKey, string $path): LibraryFolder
    {
        $library = $this->manage($actor, $libraryId);
        $folder  = $this->folders->allowedFolder($this->folders->restrictedOwner($library), $rootKey, $path);

        $added = $this->service->addFolder($libraryId, $folder->rootKey, $folder->relativePath);
        $this->record('library.folder_added', $actor, ['library_id' => $libraryId, 'folder' => $added->label()]);

        return $added;
    }

    /**
     * @param bool $deleteEntries see LibraryService::removeFolder()
     *
     * @throws LibraryException
     */
    public function removeFolder(Actor $actor, int $libraryId, int $folderId, bool $deleteEntries): void
    {
        $this->manage($actor, $libraryId);
        $folder = $this->libraries->findFolder($folderId);

        if ($folder === null || $folder->libraryId !== $libraryId) {
            throw new LibraryException('unknownFolder');
        }

        $this->service->removeFolder($folderId, $deleteEntries);
        $this->record('library.folder_removed', $actor, ['library_id' => $libraryId, 'folder' => $folder->label()]);
    }

    /**
     * @param list<int> $acceptEmpty folders confirmed to have been emptied on purpose
     *
     * @return bool false when a scan was already queued or running; the confirmation
     *              is then not recorded and has to be given again
     *
     * @throws LibraryException
     */
    public function scan(Actor $actor, int $libraryId, array $acceptEmpty = []): bool
    {
        $this->folders->assertFoldersGranted($this->manage($actor, $libraryId));

        $queued = $this->service->requestScan($libraryId, acceptEmpty: $acceptEmpty)->created;

        if ($queued && $acceptEmpty !== []) {
            $this->record('library.empty_confirmed', $actor, ['library_id' => $libraryId, 'folders' => implode(',', $acceptEmpty)]);
        }

        return $queued;
    }

    /**
     * Asks for a scan of every enabled library the person manages (one already queued or running is left as it is).
     *
     * "skipped" names the libraries that could not be scanned (a folder no longer granted), so they are not taken for ones already waiting.
     *
     * @return array{queued: int, managed: int, skipped: list<string>}
     */
    public function scanAll(Actor $actor): array
    {
        $queued  = 0;
        $managed = 0;
        $skipped = [];

        foreach ($this->visible($actor) as $library) {
            if (! $library->enabled) {
                continue;
            }

            try {
                $this->manage($actor, (int) $library->id);
            } catch (LibraryException) {
                continue; // Not theirs to manage.
            }

            $managed++;

            try {
                if ($this->scan($actor, (int) $library->id)) {
                    $queued++;
                }
            } catch (LibraryException) {
                $skipped[] = $library->name; // A folder no longer granted: the others still go.
            }
        }

        return ['queued' => $queued, 'managed' => $managed, 'skipped' => $skipped];
    }

    /**
     * @return bool false when the library already is of this kind, and nothing was done
     *
     * @throws LibraryException
     */
    public function changeKind(Actor $actor, int $libraryId, LibraryKind $kind): bool
    {
        $library = $this->manage($actor, $libraryId);
        $this->folders->assertFoldersGranted($library);

        if ($library->kind === $kind) {
            return false;
        }

        $this->service->changeKind($libraryId, $kind);
        $this->record('library.kind_changed', $actor, ['library_id' => $libraryId, 'kind' => $kind->value]);

        return true;
    }

    /**
     * @throws LibraryException
     */
    public function purgeMissing(Actor $actor, int $libraryId): int
    {
        $this->manage($actor, $libraryId);
        $count = $this->service->purgeMissing($libraryId);
        $this->record('library.purged', $actor, ['library_id' => $libraryId, 'entries' => $count]);

        return $count;
    }

    /**
     * Deletes the library and its catalog entries. Media files are not touched.
     *
     * @throws LibraryException
     */
    public function delete(Actor $actor, int $libraryId): void
    {
        $this->manage($actor, $libraryId);
        $this->service->delete($libraryId, deleteEntries: true);
        $this->record('library.deleted', $actor, ['library_id' => $libraryId]);
    }

    /**
     * What the page of one library shows.
     *
     * @param string $search part of a file's path, "" for every file; see searchTerm()
     * @param int    $page   from 1; brought into the pages there are
     *
     * @return array{counts: array<string, int>, files: list<array<string, mixed>>, matching: int, page: int, pages: int, folders: list<LibraryFolder>, lastRun: array<string, mixed>|null, scanning: bool}
     *
     * @throws LibraryException
     */
    public function overview(Actor $actor, int $libraryId, string $search = '', int $page = 1): array
    {
        $library = $this->view($actor, $libraryId);

        $matching = $this->files->countListed($libraryId, $search);
        $pages    = max(1, (int) ceil($matching / self::LISTING_LIMIT));
        $page     = max(1, min($pages, $page));
        $listed   = $this->files->listing($libraryId, self::LISTING_LIMIT, ($page - 1) * self::LISTING_LIMIT, $search);
        // A file above the account's age limit is not named either: its name says what it is.
        $allowed  = array_flip($this->withinAgeLimit($actor, array_map(static fn (array $file): int => (int) $file['id'], $listed)));

        return [
            'counts'   => $this->files->statusCounts($libraryId),
            'files'    => array_values(array_map(
                // Playable: on disk, read by a scan, and in a library that is enabled.
                static fn (array $file): array => $file + [
                    'playable' => $library->enabled && $file['status'] === 'present' && (int) $file['is_read'] === 1,
                ],
                array_filter($listed, static fn (array $file): bool => isset($allowed[(int) $file['id']])),
            )),
            'matching' => $matching,
            'page'     => $page,
            'pages'    => $pages,
            'folders'  => $this->libraries->folders($libraryId),
            'lastRun'  => $this->libraries->runs($libraryId, 1)[0] ?? null,
            'scanning' => $this->queue->isActive(ScanLibraryJob::TYPE . ':' . $libraryId),
        ];
    }

    /** What a request asks to filter the files by, as overview() takes it. */
    public static function searchTerm(mixed $value): string
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim(mb_substr($value, 0, 100)) : '';
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function record(string $event, Actor $actor, array $context): void
    {
        $this->audit->record($event, $actor->userId, address: is_cli() ? null : service('request')->getIPAddress(), context: $context);
    }
}
