<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers\Api;

use App\Controllers\BaseController;
use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\IdentityException;

abstract class ApiController extends BaseController
{
    private const PER_PAGE     = 50;
    private const MAX_PER_PAGE = 200;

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

        // A list is no object either; an empty one cannot be told from {}.
        if (! is_array($body) || ($body !== [] && array_is_list($body))) {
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
     * A device as its account and an administrator see it in a list.
     *
     * @param int|null $currentId the device that asks
     *
     * @return array{id: int, name: string, platform: string, scope: string, created_at: string, last_used_at: string|null, current: bool}
     */
    protected function describeDevice(Device $device, ?int $currentId): array
    {
        $utc = static fn (int $epoch): string => gmdate('Y-m-d\TH:i:s\Z', $epoch);

        return $this->summary($device) + [
            'created_at'   => $utc($device->createdAt),
            'last_used_at' => $device->lastUsedAt === null ? null : $utc(Time::parse($device->lastUsedAt)->getTimestamp()),
            'current'      => $device->id === $currentId,
        ];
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
        } catch (\Modules\Access\Services\AccessException $e) {
            $response = Problem::response($e->status, $e->errorCode, $e->getMessage(), $e->errors, $e->extra);

            if ($e->retryAfter > 0) {
                $response->setHeader('Retry-After', (string) $e->retryAfter);
            }

            return $response;
        }
    }

    /**
     * The page of a list asked for (docs/API.md); an unusable value is as if not given.
     *
     * @return array{int, int} the page, from 1, and how many a page holds
     */
    protected function paging(): array
    {
        return [
            $this->number($this->request->getGet('page')) ?? 1,
            min(self::MAX_PER_PAGE, $this->number($this->request->getGet('per_page')) ?? self::PER_PAGE),
        ];
    }

    /**
     * @param list<mixed>          $data  what this page holds
     * @param int                  $total of the whole list
     * @param array<string, mixed> $meta  what else is said about the list
     */
    protected function paged(array $data, int $page, int $perPage, int $total, array $meta = []): ResponseInterface
    {
        return $this->response->setJSON([
            'data' => $data,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total] + $meta,
        ]);
    }

    /** A positive whole number from the query string, or null. */
    protected function number(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9]\d{0,8}$/D', $value) === 1 ? (int) $value : null;
    }

    protected function noContent(): ResponseInterface
    {
        return $this->response->setStatusCode(204);
    }
}
