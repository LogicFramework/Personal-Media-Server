<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Controllers\Api\ApiController;
use Modules\Identity\Services\Profile;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Sessions\PlaybackException;
use Modules\Playback\Services\Sessions\WebSession;

/**
 * /api/v1/playback (docs/API.md). The routes require a selected profile.
 */
class PlaybackController extends ApiController
{
    public function create(): ResponseInterface
    {
        return $this->playback(fn (): ResponseInterface => $this->json(
            Services::playback()->create(
                $this->account(),
                $this->profile(),
                $this->body(),
                WebSession::remember($this->request, $this->response),
            ),
            201,
        ));
    }

    public function show(string $id): ResponseInterface
    {
        return $this->playback(fn (): ResponseInterface => $this->json(
            Services::playback()->status($this->account(), $this->profile(), $id),
        ));
    }

    public function seek(string $id): ResponseInterface
    {
        return $this->playback(fn (): ResponseInterface => $this->json(
            Services::playback()->seek($this->account(), $this->profile(), $id, $this->body()),
        ));
    }

    public function delete(string $id): ResponseInterface
    {
        return $this->playback(function () use ($id): ResponseInterface {
            Services::playback()->stop($this->account(), $this->profile(), $id, $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    private function profile(): Profile
    {
        // The route filter guarantees a selected profile.
        return service('activeProfile')->current($this->account());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): ResponseInterface
    {
        // The body can carry a token.
        // setHeader() would merge into the framework's default Cache-Control.
        return $this->response->removeHeader('Cache-Control')->setHeader('Cache-Control', 'no-store')
            ->setStatusCode($status)->setJSON($data);
    }

    /**
     * @param Closure(): ResponseInterface $action
     */
    private function playback(Closure $action): ResponseInterface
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
