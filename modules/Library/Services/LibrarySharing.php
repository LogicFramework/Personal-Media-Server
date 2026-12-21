<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\AuditLog;
use Modules\Library\Repositories\AccessRepository;
use Modules\Library\Repositories\LibraryRepository;

/**
 * Who else sees a library: everyone, or accounts one by one. Only its owner and administrators
 * change that.
 */
class LibrarySharing
{
    public function __construct(
        private readonly LibraryAccess $libraryAccess,
        private readonly AccessRepository $access,
        private readonly LibraryRepository $libraries,
        private readonly AccountService $accounts,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * @return list<int> ids of the accounts the library is shared with one by one
     *
     * @throws LibraryException
     */
    public function sharedWith(Actor $actor, int $libraryId): array
    {
        $this->libraryAccess->manage($actor, $libraryId);

        return $this->access->sharedWith($libraryId);
    }

    /**
     * @param list<int> $userIds
     *
     * @throws LibraryException
     */
    public function share(Actor $actor, int $libraryId, bool $everyone, array $userIds): void
    {
        $library = $this->libraryAccess->manage($actor, $libraryId);
        $userIds = array_values(array_unique(array_diff($userIds, [$library->ownerUserId])));

        if (array_diff($userIds, array_column($this->accounts->all(), 'id')) !== []) {
            throw new LibraryException('unknownAccount');
        }

        $this->libraries->transaction(function () use ($libraryId, $everyone, $userIds): void {
            $this->access->replaceSharing($libraryId, $everyone, $userIds);
        });
        $this->record('library.shared', $actor, ['library_id' => $libraryId, 'everyone' => $everyone, 'accounts' => implode(',', $userIds)]);
    }

    /**
     * @return list<array{id: int, username: string}> everyone but the owner and administrators,
     *                                                who see everything anyway
     *
     * @throws LibraryException
     */
    public function shareCandidates(Actor $actor, Library $library): array
    {
        $library  = $this->libraryAccess->manage($actor, $library->id);
        $accounts = array_filter(
            $this->accounts->all(),
            static fn (array $account): bool => ! $account['isAdmin'] && $account['id'] !== $library->ownerUserId,
        );

        return array_values(array_map(
            static fn (array $account): array => ['id' => $account['id'], 'username' => $account['username']],
            $accounts,
        ));
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function record(string $event, Actor $actor, array $context): void
    {
        $this->audit->record($event, $actor->userId, address: is_cli() ? null : service('request')->getIPAddress(), context: $context);
    }
}
