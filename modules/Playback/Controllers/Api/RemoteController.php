<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Controllers\Api\ApiController;
use Modules\Playback\Services\Sessions\PlaybackException;

/**
 * /api/v1/remote (docs/API.md): a phone as the remote of a player of the same account. The routes
 * require a selected profile.
 */
class RemoteController extends ApiController
{
    /** A player page registers. */
    public function register(): ResponseInterface
    {
        return $this->remote(function (): ResponseInterface {
            $body = $this->body();
            $file = $body['media_file_id'] ?? null;

            if (! is_int($file) || $file < 1) {
                throw PlaybackException::invalid('media_file_id');
            }

            $id = service('remotePlayers')->register($this->account(), $file, is_array($body['state'] ?? null) ? $body['state'] : []);

            return $this->json(['id' => $id], 201);
        });
    }

    /** A player says where it is and takes its commands. */
    public function report(string $id): ResponseInterface
    {
        return $this->remote(function () use ($id): ResponseInterface {
            $body = $this->body();

            return $this->json(['commands' => service('remotePlayers')->report($this->account(), $id, is_array($body['state'] ?? null) ? $body['state'] : [])]);
        });
    }

    public function close(string $id): ResponseInterface
    {
        return $this->remote(function () use ($id): ResponseInterface {
            service('remotePlayers')->close($this->account(), $id);

            return $this->noContent();
        });
    }

    /** What the account plays now, for its phone. */
    public function index(): ResponseInterface
    {
        return $this->remote(fn (): ResponseInterface => $this->json(['data' => service('remotePlayers')->active($this->account())]));
    }

    /** A phone presses a button. */
    public function command(string $id): ResponseInterface
    {
        return $this->remote(function () use ($id): ResponseInterface {
            $body    = $this->body();
            $command = $body['command'] ?? null;

            if (! is_string($command)) {
                throw PlaybackException::invalid('command');
            }

            service('remotePlayers')->command($this->account(), $id, $command, $body['value'] ?? null);

            return $this->response->setStatusCode(202);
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
    private function remote(Closure $action): ResponseInterface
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
