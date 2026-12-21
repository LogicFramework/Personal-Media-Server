<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Api;

use App\Controllers\BaseController;
use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Modules\Access\Services\AccessException;
use Modules\Identity\Services\IdentityException;

/**
 * Shared by the revision 2 endpoints: a JSON object body, problem documents for refusals.
 */
abstract class AccessApiController extends BaseController
{
    /** @return array<string, mixed> */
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

        if (! is_array($body) || ($body !== [] && array_is_list($body))) {
            throw AccessException::invalid(['body' => lang('Identity.error.json')]);
        }

        return $body;
    }

    /** @param array<string, mixed> $body */
    protected function text(array $body, string $key): string
    {
        return is_string($body[$key] ?? null) ? $body[$key] : '';
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{kind: string, name: ?string, platform: ?string}
     */
    protected function client(array $body): array
    {
        $c = is_array($body['client'] ?? null) ? $body['client'] : [];

        return [
            'kind'     => ($c['kind'] ?? 'browser') === 'app' ? 'app' : 'browser',
            'name'     => is_string($c['name'] ?? null) ? $c['name'] : null,
            'platform' => is_string($c['platform'] ?? null) ? $c['platform'] : null,
        ];
    }

    protected function account(): User
    {
        return auth()->user();
    }

    protected function address(): string
    {
        return $this->request->getIPAddress();
    }

    protected function locale(): string
    {
        $l = (string) $this->request->getLocale();

        return in_array($l, ['en', 'ro'], true) ? $l : 'en';
    }

    /** @param Closure(): ResponseInterface $action */
    protected function handle(Closure $action): ResponseInterface
    {
        try {
            return $action()->setHeader('Cache-Control', 'no-store');
        } catch (AccessException $e) {
            $response = Problem::response($e->status, $e->errorCode, $e->getMessage(), $e->errors, $e->extra);

            if ($e->retryAfter > 0) {
                $response->setHeader('Retry-After', (string) $e->retryAfter);
            }

            return $response;
        } catch (IdentityException $e) {
            $response = Problem::response($e->status, $e->errorCode, $e->getMessage(), $e->errors, $e->extra);

            if ($e->retryAfter > 0) {
                $response->setHeader('Retry-After', (string) $e->retryAfter);
            }

            return $response;
        }
    }
}
