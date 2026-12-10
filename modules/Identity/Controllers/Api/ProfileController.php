<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Services\Profile;

class ProfileController extends ApiController
{
    public function index(): ResponseInterface
    {
        $profiles = array_map(
            static fn (Profile $profile): array => $profile->toPublicArray(),
            service('profiles')->list($this->account()),
        );

        return $this->response->setJSON([
            'data' => $profiles,
            'meta' => ['page' => 1, 'per_page' => count($profiles), 'total' => count($profiles)],
        ]);
    }

    public function create(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $profile = service('profiles')->create($this->account(), $this->body());

            return $this->response->setStatusCode(201)->setJSON($profile->toPublicArray());
        });
    }

    public function update(int $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $body    = $this->body();
            $profile = service('profiles')->update(
                $this->account(),
                $id,
                array_intersect_key($body, array_flip([
                    'name', 'avatar', 'locale', 'pin',
                    'preferred_audio_lang', 'preferred_subtitle_lang', 'subtitle_mode', 'view_mode', 'autoplay_next',
                ])),
                $this->proof($body, 'current_pin'),
            );
            service('activeProfile')->refresh($profile);

            return $this->response->setJSON($profile->toPublicArray());
        });
    }

    public function delete(int $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            service('profiles')->delete($this->account(), $id, $this->proof($this->body(), 'current_pin'));

            return $this->noContent();
        });
    }

    public function select(int $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $profile = service('profiles')->authorize($this->account(), $id, $this->proof($this->body(), 'pin'));
            service('activeProfile')->activate($profile);

            return $this->response->setJSON($profile->toPublicArray());
        });
    }
}
