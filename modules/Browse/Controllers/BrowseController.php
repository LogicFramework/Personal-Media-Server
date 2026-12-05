<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Profile;
use Modules\Library\Services\Actor;

/**
 * Who is browsing. The routes require a selected profile.
 */
abstract class BrowseController extends BaseController
{
    protected function actor(): Actor
    {
        $account = $this->account();

        return new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }

    protected function profile(): Profile
    {
        return service('activeProfile')->current($this->account());
    }

    protected function query(string $name): string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : '';
    }

    /**
     * @return array<array-key, mixed> the parameters of the address
     */
    protected function filters(): array
    {
        $query = $this->request->getGet();

        return is_array($query) ? $query : [];
    }

    /** A title id from an address; 0, which no title has, for one too long to be an id. */
    protected function id(string $id): int
    {
        // Longer numbers than any id would overflow, in PHP and in PostgreSQL.
        return strlen($id) <= 18 ? (int) $id : 0;
    }

    private function account(): User
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();

        return $account;
    }
}
