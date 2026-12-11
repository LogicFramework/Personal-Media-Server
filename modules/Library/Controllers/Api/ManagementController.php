<?php

declare(strict_types=1);

namespace Modules\Library\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Controllers\Api\ApiController;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Services\Actor;
use Modules\Library\Services\LibraryException;

/**
 * What managing libraries and the server through the API shares
 * (docs/API.md). The routes require a selected profile, and the administration
 * routes an administrator.
 */
abstract class ManagementController extends ApiController
{
    /**
     * Also turns a refusal about libraries into a problem document.
     *
     * @param Closure(): ResponseInterface $action
     */
    protected function handle(Closure $action): ResponseInterface
    {
        return parent::handle(static function () use ($action): ResponseInterface {
            try {
                return $action();
            } catch (LibraryException $e) {
                return Problem::response($e->status(), $e->apiCode(), $e->getMessage());
            }
        });
    }

    protected function actor(): Actor
    {
        $account = $this->account();

        return new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }

    /**
     * For a change the web asks the password for again.
     *
     * @throws IdentityException
     */
    protected function confirmed(): void
    {
        if (! service('signIn')->isPasswordRecentlyConfirmed()) {
            throw IdentityException::confirmationRequired();
        }
    }

    /**
     * The folder a body names. An empty one is the whole media root, so
     * nothing else may be taken for it.
     *
     * @param array<string, mixed> $body
     *
     * @throws LibraryException
     */
    protected function folderPath(array $body): string
    {
        return is_string($body['path'] ?? null) ? $body['path'] : throw new LibraryException('folder');
    }

    /** An id from an address; 0, which nothing has, for one too long to be an id. */
    protected function id(string $value): int
    {
        // Longer numbers than any id would overflow, in PHP and in the database.
        return strlen($value) <= 18 ? (int) $value : 0;
    }

    protected function iso(?int $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
