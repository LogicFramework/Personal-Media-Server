<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Activity\Services\ActivityException;
use Modules\Browse\Services\Card;
use Modules\Catalog\Services\TitleContext;

/**
 * /api/v1/lists (docs/API.md): the lists a person names themselves, and those shared with them.
 * Who may read or change one is decided by ListService; another account's list that is not
 * shared answers 404, the same as one that does not exist.
 */
class CustomListController extends CatalogApiController
{
    public function index(): ResponseInterface
    {
        $lists = service('profileLists')->customLists($this->actor(), $this->profile()->id);

        return $this->response->setJSON([
            'own'    => array_map(static fn (array $l): array => ['id' => $l['id'], 'name' => $l['name'], 'count' => $l['count'], 'shared_with' => $l['sharedWith']], $lists['own']),
            'shared' => $lists['shared'],
        ]);
    }

    public function create(): ResponseInterface
    {
        return $this->lists(function (): ResponseInterface {
            $id = service('profileLists')->createList($this->profile()->id, $this->text($this->body(), 'name'));

            return $this->response->setStatusCode(201)->setJSON(['id' => $id]);
        });
    }

    public function show(string $id): ResponseInterface
    {
        return $this->lists(function () use ($id): ResponseInterface {
            $actor     = $this->actor();
            $list      = service('profileLists')->customList($actor, $this->profile()->id, $this->id($id));
            $presenter = service('apiPresenter');
            $cards     = service('titleCards')->of($actor, $this->profile()->id, array_map(static fn (TitleContext $c) => $c->title, $list['entries']));

            return $this->response->setJSON([
                'id'          => $list['id'],
                'name'        => $list['name'],
                'owner'       => $list['owner'],
                'mine'        => $list['mine'],
                'shared_with' => $list['sharedWith'],
                'items'       => array_map(static fn (Card $card): array => $presenter->card($card, $actor->userId), $cards),
            ]);
        });
    }

    /** A new name, the accounts it is shared with, or both. */
    public function update(string $id): ResponseInterface
    {
        return $this->lists(function () use ($id): ResponseInterface {
            $body    = $this->body();
            $lists   = service('profileLists');
            $profile = $this->profile()->id;

            if (array_key_exists('name', $body)) {
                $lists->renameList($profile, $this->id($id), is_string($body['name']) ? $body['name'] : '');
            }

            if (array_key_exists('shared_with', $body)) {
                $ids = $body['shared_with'];

                if (! is_array($ids) || array_filter($ids, static fn (mixed $v): bool => ! is_int($v)) !== []) {
                    throw ActivityException::shareWith();
                }

                $lists->shareList($profile, $this->id($id), array_values($ids), $this->actor()->userId);
            }

            return $this->show($id);
        });
    }

    public function delete(string $id): ResponseInterface
    {
        return $this->lists(function () use ($id): ResponseInterface {
            service('profileLists')->deleteList($this->profile()->id, $this->id($id));

            return $this->noContent();
        });
    }

    public function add(string $id, string $titleId): ResponseInterface
    {
        return $this->lists(function () use ($id, $titleId): ResponseInterface {
            service('profileLists')->addToList($this->actor(), $this->profile()->id, $this->id($id), $this->id($titleId));

            return $this->noContent();
        });
    }

    public function remove(string $id, string $titleId): ResponseInterface
    {
        return $this->lists(function () use ($id, $titleId): ResponseInterface {
            service('profileLists')->removeFromList($this->profile()->id, $this->id($id), $this->id($titleId));

            return $this->noContent();
        });
    }

    /** The titles in a new order: `{ "title_ids": [...] }`. */
    public function order(string $id): ResponseInterface
    {
        return $this->lists(function () use ($id): ResponseInterface {
            $ids = $this->body()['title_ids'] ?? null;

            if (! is_array($ids) || array_filter($ids, static fn (mixed $v): bool => ! is_int($v)) !== []) {
                return Problem::response(422, 'validation_failed', lang('Activity.error.validation'));
            }

            service('profileLists')->orderList($this->actor(), $this->profile()->id, $this->id($id), array_values($ids));

            return $this->noContent();
        });
    }

    /**
     * @param Closure(): ResponseInterface $action
     */
    private function lists(Closure $action): ResponseInterface
    {
        return $this->handle(function () use ($action): ResponseInterface {
            try {
                return $action();
            } catch (ActivityException $e) {
                return match ($e->errorCode) {
                    'listNotFound', 'notFound' => Problem::response(404, 'not_found', $e->getMessage()),
                    default                    => Problem::response(422, 'validation_failed', $e->getMessage()),
                };
            }
        });
    }
}
