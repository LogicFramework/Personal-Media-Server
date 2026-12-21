<?php

declare(strict_types=1);

namespace Modules\Subtitles\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Controllers\Api\ApiController;
use Modules\Identity\Services\Profile;
use Modules\Playback\Services\Sessions\PlaybackAccess;
use Modules\Subtitles\Config\Services;
use Modules\Subtitles\Services\SubtitleSearchException;

/**
 * Subtitle search for a file (docs/API.md). The routes require a selected profile;
 * the file must be one the account may play.
 */
class SubtitleSearchController extends ApiController
{
    public function show(string $file): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->json(
            Services::subtitleSearch()->state(PlaybackAccess::actor($this->account()), $this->profile(), $this->id($file), $this->language()),
        ));
    }

    public function search(string $file): ResponseInterface
    {
        return $this->guard(function () use ($file): ResponseInterface {
            $body  = $this->body();
            $state = Services::subtitleSearch()->search(
                PlaybackAccess::actor($this->account()),
                $this->profile(),
                $this->id($file),
                $this->text($body, 'language') ?: null,
                ($body['retry'] ?? false) === true,
            );

            // Accepted while a worker is still looking.
            return $this->json($state, $state['status'] === 'pending' ? 202 : 200);
        });
    }

    public function download(string $file): ResponseInterface
    {
        return $this->guard(function () use ($file): ResponseInterface {
            $body = $this->body();

            return $this->json(
                Services::subtitleSearch()->requestDownload(
                    PlaybackAccess::actor($this->account()),
                    $this->profile(),
                    $this->id($file),
                    $this->text($body, 'result'),
                ),
                202,
            );
        });
    }

    public function downloadStatus(string $id): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->json(
            Services::subtitleSearch()->download(PlaybackAccess::actor($this->account()), $this->id($id)),
        ));
    }

    private function profile(): Profile
    {
        // The route filter guarantees a selected profile.
        return service('activeProfile')->current($this->account());
    }

    /** Longer numbers than any id would overflow, in PHP and in SQLite. */
    private function id(string $value): int
    {
        return strlen($value) <= 18 ? (int) $value : 0;
    }

    private function language(): ?string
    {
        $language = $this->request->getGet('language');

        return is_string($language) && $language !== '' ? $language : null;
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
    private function guard(Closure $action): ResponseInterface
    {
        return $this->handle(function () use ($action): ResponseInterface {
            try {
                return $action();
            } catch (SubtitleSearchException $e) {
                return Problem::response($e->status, $e->errorCode, $e->getMessage());
            }
        });
    }
}
