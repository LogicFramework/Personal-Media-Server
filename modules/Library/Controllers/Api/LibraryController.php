<?php

declare(strict_types=1);

namespace Modules\Library\Controllers\Api;

use App\Support\Demo;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryAccess;
use Modules\Library\Services\LibraryException;
use Modules\Library\Services\LibraryFolder;

/**
 * The libraries of the signed-in account for apps (LIB-11 to LIB-13), as the web
 * pages manage them. Every decision about who may do what is taken by
 * LibraryAccess; the routes are not for administrators only.
 */
class LibraryController extends ManagementController
{
    /** Of the web form: once a day. */
    private const DEFAULT_INTERVAL = 1440;

    public function index(): ResponseInterface
    {
        $actor            = $this->actor();
        $access           = service('libraryAccess');
        [$page, $perPage] = $this->paging();
        $libraries        = $access->visible($actor);
        $owners           = $this->usernames();

        return $this->response->setJSON([
            'data' => array_map(
                fn (Library $library): array => $this->describe($actor, $library, $owners),
                array_slice($libraries, ($page - 1) * $perPage, $perPage),
            ),
            'meta'       => ['page' => $page, 'per_page' => $perPage, 'total' => count($libraries)],
            'can_create' => $access->canCreate($actor),
        ]);
    }

    /**
     * The folder picker: for a library (`library_id`), as its owner is limited;
     * otherwise for a new library or, for an administrator, for folder access.
     */
    public function browse(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $actor  = $this->actor();
            $access = service('libraryAccess');
            $id     = $this->query('library_id');

            if ($id !== '') {
                $restrictedTo = service('folderAccess')->restrictedOwner($access->manage($actor, ctype_digit($id) ? $this->id($id) : 0));
            } elseif ($access->canCreate($actor)) {
                $restrictedTo = $actor->isAdmin ? null : $actor->userId;
            } else {
                throw new LibraryException('notGranted');
            }

            $picker = service('folderAccess')->picker($restrictedTo, $this->query('root'), $this->query('path'));

            return $this->response->setJSON([
                'has_media_roots' => $picker['hasRoots'],
                'starts'          => $picker['starts'],
                'folder'          => $picker['folder'],
            ]);
        });
    }

    public function create(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body = $this->body();
            $kind = LibraryKind::tryFrom($this->text($body, 'kind')) ?? throw new LibraryException('kind');

            $path  = $this->folderPath($body);
            $actor = $this->actor();

            ['library' => $library, 'scanning' => $scanning] = service('libraryAccess')->createAndScan(
                $actor,
                $this->text($body, 'name'),
                $kind,
                array_key_exists('scan_interval_minutes', $body) ? $this->interval($body['scan_interval_minutes']) : self::DEFAULT_INTERVAL,
                $this->text($body, 'root'),
                $path,
            );

            return $this->response->setStatusCode(201)->setJSON(
                $this->describe($actor, $library, $this->usernames()) + ['scanning' => $scanning],
            );
        });
    }

    public function show(string $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $actor   = $this->actor();
            $access  = service('libraryAccess');
            $library = $access->view($actor, $this->id($id));
            $manages = $access->canManage($actor, $library);

            $overview = $access->overview(
                $actor,
                $library->id,
                LibraryAccess::searchTerm($this->request->getGet('q')),
                $this->number($this->request->getGet('page')) ?? 1,
            );
            $run = $overview['lastRun'];

            $details = $this->describe($actor, $library, $this->usernames()) + [
                'counts' => [
                    'present' => $overview['counts']['present'] ?? 0,
                    'missing' => $overview['counts']['missing'] ?? 0,
                    'error'   => $overview['counts']['error'] ?? 0,
                ],
                'scanning' => $overview['scanning'],
                'last_run' => $run === null ? null : [
                    'status'     => $run['status'],
                    'started_at' => $this->iso(Time::parse((string) $run['started_at'])->getTimestamp()),
                    // It can name files and folders of the server.
                    'message' => $manages && ! Demo::on() && (string) $run['message'] !== '' ? (string) $run['message'] : null,
                ],
                'files' => [
                    'data' => array_map(static fn (array $file): array => [
                        'id'       => (int) $file['id'],
                        'path'     => $file['relative_path'],
                        'status'   => $file['status'],
                        'playable' => $file['playable'],
                    ], $overview['files']),
                    'meta' => ['page' => $overview['page'], 'per_page' => LibraryAccess::LISTING_LIMIT, 'total' => $overview['matching']],
                ],
            ];

            if ($manages) {
                $details += [
                    'folders'            => array_map($this->describeFolder(...), $overview['folders']),
                    'shared_with'        => service('librarySharing')->sharedWith($actor, $library->id),
                    'shareable_accounts' => service('librarySharing')->shareCandidates($actor, $library),
                ];
            }

            return $this->response->setJSON($details);
        });
    }

    public function update(string $id): ResponseInterface
    {
        return $this->change($id, function (Library $library): ResponseInterface {
            $body    = $this->body();
            $enabled = array_key_exists('enabled', $body) ? $body['enabled'] : $library->enabled;

            if (! is_bool($enabled)) {
                throw IdentityException::invalid(['enabled' => lang('Library.api.yesOrNo')]);
            }

            $actor  = $this->actor();
            $access = service('libraryAccess');
            $access->update(
                $actor,
                $library->id,
                array_key_exists('name', $body) ? $this->text($body, 'name') : $library->name,
                array_key_exists('scan_interval_minutes', $body)
                    ? $this->interval($body['scan_interval_minutes'])
                    : $library->scanIntervalMinutes,
                $enabled,
            );

            return $this->response->setJSON($this->describe($actor, $access->view($actor, $library->id), $this->usernames()));
        });
    }

    public function scan(string $id): ResponseInterface
    {
        return $this->change($id, function (Library $library): ResponseInterface {
            $queued = service('libraryAccess')->scan($this->actor(), $library->id, $this->ids($this->body(), 'accept_empty'));

            return $this->response->setStatusCode(202)->setJSON(['queued' => $queued]);
        });
    }

    public function kind(string $id): ResponseInterface
    {
        return $this->change($id, function (Library $library): ResponseInterface {
            $kind = LibraryKind::tryFrom($this->text($this->body(), 'kind')) ?? throw new LibraryException('kind');

            return $this->response->setJSON(['changed' => service('libraryAccess')->changeKind($this->actor(), $library->id, $kind)]);
        });
    }

    public function addFolder(string $id): ResponseInterface
    {
        return $this->change($id, function (Library $library): ResponseInterface {
            $body   = $this->body();
            ['folder' => $folder] = service('libraryAccess')->addFolderAndScan(
                $this->actor(),
                $library->id,
                $this->text($body, 'root'),
                $this->folderPath($body),
            );

            return $this->response->setStatusCode(201)->setJSON($this->describeFolder($folder));
        });
    }

    /** Deleting the folder's catalog entries too takes a JSON `true` and the password. */
    public function removeFolder(string $id, string $folderId): ResponseInterface
    {
        return $this->change($id, function (Library $library) use ($folderId): ResponseInterface {
            $deleteEntries = ($this->body()['delete_entries'] ?? null) === true;

            if ($deleteEntries) {
                $this->confirmed();
            }

            service('libraryAccess')->removeFolder($this->actor(), $library->id, $this->id($folderId), $deleteEntries);

            return $this->noContent();
        });
    }

    /** Replaces the sharing, so both parts have to be sent. */
    public function share(string $id): ResponseInterface
    {
        return $this->change($id, function (Library $library): ResponseInterface {
            $body     = $this->body();
            $everyone = $body['everyone'] ?? null;
            $errors   = [];

            if (! is_bool($everyone)) {
                $errors['everyone'] = lang('Library.api.yesOrNo');
            }

            if (! $this->isIdList($body['accounts'] ?? null)) {
                $errors['accounts'] = lang('Library.api.ids');
            }

            if ($errors !== []) {
                throw IdentityException::invalid($errors);
            }

            service('librarySharing')->share($this->actor(), $library->id, $everyone, $body['accounts']);

            return $this->noContent();
        }, confirm: true);
    }

    public function purgeMissing(string $id): ResponseInterface
    {
        return $this->change($id, fn (Library $library): ResponseInterface => $this->response->setJSON([
            'removed' => service('libraryAccess')->purgeMissing($this->actor(), $library->id),
        ]), confirm: true);
    }

    public function delete(string $id): ResponseInterface
    {
        return $this->change($id, function (Library $library): ResponseInterface {
            service('libraryAccess')->delete($this->actor(), $library->id);

            return $this->noContent();
        }, confirm: true);
    }

    /**
     * Runs a change to one library in the order of the web pages: first whether
     * the account may make it, then the password if the action asks for it,
     * then the action.
     *
     * @param Closure(Library): ResponseInterface $action
     */
    private function change(string $id, Closure $action, bool $confirm = false): ResponseInterface
    {
        return $this->handle(function () use ($id, $action, $confirm): ResponseInterface {
            $library = service('libraryAccess')->manage($this->actor(), $this->id($id));

            if ($confirm) {
                $this->confirmed();
            }

            return $action($library);
        });
    }

    /**
     * @param array<int, string> $owners usernames by account id
     *
     * @return array<string, mixed>
     */
    private function describe(Actor $actor, Library $library, array $owners): array
    {
        $access = service('libraryAccess');
        $owner  = $library->ownerUserId;

        return [
            'id'                    => $library->id,
            'name'                  => $library->name,
            'kind'                  => $library->kind->value,
            'enabled'               => $library->enabled,
            'scan_interval_minutes' => $library->scanIntervalMinutes,
            'owner'                 => $owner !== null && isset($owners[$owner]) ? ['id' => $owner, 'username' => $owners[$owner]] : null,
            'shared_with_everyone'  => $library->sharedAll,
            'group'                 => $access->groupOf($actor, $library),
            'can_manage'            => $access->canManage($actor, $library),
        ];
    }

    /**
     * @return array{id: int, root: string, path: string}
     */
    private function describeFolder(LibraryFolder $folder): array
    {
        return ['id' => $folder->id, 'root' => $folder->rootKey, 'path' => $folder->relativePath];
    }

    /** A value of the query string; one that is not text counts as empty. */
    private function query(string $name): string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : '';
    }

    /**
     * @return array<int, string>
     */
    private function usernames(): array
    {
        return array_column(service('accounts')->all(), 'username', 'id');
    }

    /**
     * @return int|null minutes; null for manual scans only
     *
     * @throws LibraryException
     */
    private function interval(mixed $value): ?int
    {
        return $value === null || is_int($value) ? $value : throw new LibraryException('interval');
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<int> empty when the body does not name the key
     *
     * @throws IdentityException
     */
    private function ids(array $body, string $key): array
    {
        $ids = array_key_exists($key, $body) ? $body[$key] : [];

        return $this->isIdList($ids) ? $ids : throw IdentityException::invalid([$key => lang('Library.api.ids')]);
    }

    private function isIdList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, is_int(...)) === $value;
    }
}
