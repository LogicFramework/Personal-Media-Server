<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\AuditLog;
use Modules\Library\Repositories\AccessRepository;
use Modules\Library\Repositories\LibraryRepository;

/**
 * An administrator gives an account folders to build libraries from, and takes them away.
 */
class FolderGrants
{
    public function __construct(
        private readonly AccessRepository $access,
        private readonly LibraryRepository $libraries,
        private readonly FolderAccess $folders,
        private readonly AccountService $accounts,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * @return list<FolderGrant> Of every account.
     *
     * @throws LibraryException
     */
    public function allGrants(Actor $actor): array
    {
        $this->assertAdmin($actor);

        return $this->access->grants();
    }

    /**
     * @throws LibraryException
     */
    public function grant(Actor $actor, int $userId, string $rootKey, string $path): void
    {
        $this->assertAdmin($actor);

        if (! in_array($userId, array_column($this->accounts->all(), 'id'), true)) {
            throw new LibraryException('unknownAccount');
        }

        $folder = $this->folders->allowedFolder(null, $rootKey, $path);

        if (! $this->access->insertGrant($userId, $folder->rootKey, $folder->relativePath)) {
            throw new LibraryException('grantExists');
        }

        $this->record('folder.granted', $actor, ['account' => $userId, 'folder' => $folder->rootKey . ':' . $folder->relativePath]);
    }

    /**
     * Takes a folder away. Libraries of that account which are no longer covered
     * are disabled, which hides them from others and stops scans; nothing is deleted.
     *
     * @return int number of libraries disabled
     *
     * @throws LibraryException
     */
    public function revoke(Actor $actor, int $grantId): int
    {
        $this->assertAdmin($actor);
        $grant = $this->access->findGrant($grantId) ?? throw new LibraryException('unknownGrant');

        $disabled = $this->libraries->transaction(function () use ($grant): int {
            $this->access->deleteGrant($grant->id);

            return $this->disableWithoutFolders($grant->userId);
        });

        // A stored path may not be text, which the log cannot hold.
        $folder = mb_scrub($grant->label(), 'UTF-8');
        $this->record('folder.revoked', $actor, ['account' => $grant->userId, 'folder' => $folder, 'disabled' => $disabled]);

        return $disabled;
    }

    /**
     * Disables the libraries of an account that hold folders not given to it,
     * for example after it stopped being an administrator.
     *
     * @return int number of libraries disabled
     *
     * @throws LibraryException
     */
    public function disableUngranted(Actor $actor, int $userId): int
    {
        $this->assertAdmin($actor);

        $disabled = $this->libraries->transaction(fn (): int => $this->disableWithoutFolders($userId));

        if ($disabled > 0) {
            $this->record('library.disabled', $actor, ['account' => $userId, 'disabled' => $disabled]);
        }

        return $disabled;
    }

    private function disableWithoutFolders(int $userId): int
    {
        $disabled = 0;

        foreach ($this->libraries->all() as $library) {
            if ($library->ownerUserId === $userId && $library->enabled && ! $this->folders->foldersGranted($library)) {
                $this->libraries->update($library->id, $library->name, $library->scanIntervalMinutes, false);
                $disabled++;
            }
        }

        return $disabled;
    }

    /**
     * @throws LibraryException
     */
    private function assertAdmin(Actor $actor): void
    {
        if (! $actor->isAdmin) {
            throw new LibraryException('forbidden');
        }
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function record(string $event, Actor $actor, array $context): void
    {
        $this->audit->record($event, $actor->userId, address: is_cli() ? null : service('request')->getIPAddress(), context: $context);
    }
}
