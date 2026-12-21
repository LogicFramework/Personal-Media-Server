<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;

/**
 * The account on whose behalf something is done.
 */
final readonly class Actor
{
    public function __construct(
        public int $userId,
        public bool $isAdmin,
    ) {
    }

    /** The account as it is now: an administrator when it is in that group. */
    public static function of(User $account): self
    {
        return new self((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }
}
