<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers\Api;

use App\Controllers\BaseController;
use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\Proof;

abstract class ApiController extends BaseController
{
    /**
     * The JSON object in the request body; empty when there is none.
     *
     * @return array<string, mixed>
     *
     * @throws IdentityException
     */
    protected function body(): array
    {
        if ((string) $this->request->getBody() === '') {
            return [];
        }

        try {
            $body = $this->request->getJSON(true);
        } catch (HTTPException) {
            $body = null;
        }

        if (! is_array($body)) {
            throw IdentityException::invalid(['body' => lang('Identity.error.json')]);
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $body
     */
    protected function text(array $body, string $key): string
    {
        return is_string($body[$key] ?? null) ? $body[$key] : '';
    }

    /**
     * @param array<string, mixed> $body
     */
    protected function proof(array $body, string $pinKey): Proof
    {
        return new Proof($this->text($body, $pinKey), $this->text($body, 'password'), $this->request->getIPAddress());
    }

    protected function account(): User
    {
        // The global filter guarantees a signed-in account.
        return auth()->user();
    }

    /**
     * @return array{id: int, username: string, role: string}
     */
    protected function describeAccount(User $user): array
    {
        return [
            'id'       => (int) $user->id,
            'username' => (string) $user->username,
            'role'     => $user->inGroup(AccountService::ROLE_ADMIN)
                ? AccountService::ROLE_ADMIN
                : AccountService::ROLE_MEMBER,
        ];
    }

    /**
     * @return array{id: int, name: string, platform: string, scope: string}
     */
    protected function summary(Device $device): array
    {
        return ['id' => $device->id, 'name' => $device->name, 'platform' => $device->platform, 'scope' => $device->scope];
    }

    /**
     * Runs the action and turns refusals into problem documents.
     *
     * @param Closure(): ResponseInterface $action
     */
    protected function handle(Closure $action): ResponseInterface
    {
        try {
            return $action();
        } catch (IdentityException $e) {
            $response = Problem::response($e->status, $e->errorCode, $e->getMessage(), $e->errors);

            if ($e->retryAfter > 0) {
                $response->setHeader('Retry-After', (string) $e->retryAfter);
            }

            return $response;
        }
    }

    protected function noContent(): ResponseInterface
    {
        return $this->response->setStatusCode(204);
    }
}
