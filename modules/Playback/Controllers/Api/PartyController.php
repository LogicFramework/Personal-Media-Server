<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Controllers\Api\ApiController;
use Modules\Playback\Services\Sessions\PlaybackException;

/**
 * /api/v1/parties (docs/API.md): watching one file together. The routes require a selected profile.
 */
class PartyController extends ApiController
{
    public function create(): ResponseInterface
    {
        return $this->party(function (): ResponseInterface {
            $body = $this->body();
            $file = $body['media_file_id'] ?? null;

            if (! is_int($file) || $file < 1) {
                throw PlaybackException::invalid('media_file_id');
            }

            $position = is_int($body['position_ms'] ?? null) ? $body['position_ms'] : 0;
            $code     = service('watchParties')->create($this->account(), service('activeProfile')->current($this->account()), $file, $position);

            return $this->json(['code' => $code, 'url' => '/party/' . $code], 201);
        });
    }

    public function show(string $code): ResponseInterface
    {
        return $this->party(fn (): ResponseInterface => $this->json(service('watchParties')->state($this->account(), $code)));
    }

    public function update(string $code): ResponseInterface
    {
        return $this->party(fn (): ResponseInterface => $this->json(service('watchParties')->change($this->account(), $code, $this->body())));
    }

    public function delete(string $code): ResponseInterface
    {
        return $this->party(function () use ($code): ResponseInterface {
            service('watchParties')->leave($this->account(), $code);

            return $this->noContent();
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): ResponseInterface
    {
        return $this->response->removeHeader('Cache-Control')->setHeader('Cache-Control', 'no-store')
            ->setStatusCode($status)->setJSON($data);
    }

    /**
     * @param Closure(): ResponseInterface $action
     */
    private function party(Closure $action): ResponseInterface
    {
        return $this->handle(function () use ($action): ResponseInterface {
            try {
                return $action();
            } catch (PlaybackException $e) {
                return Problem::response($e->status, $e->errorCode, $e->getMessage(), $e->errors);
            }
        });
    }
}
