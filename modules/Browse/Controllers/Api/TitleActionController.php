<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Catalog\Services\Title;
use Modules\Library\Controllers\Api\ManagementController;

/**
 * What an app does with the title it shows: a new lookup, or a scan of its
 * library. Both only queue a job. The routes require a selected profile, and
 * the lookup an administrator.
 */
class TitleActionController extends ManagementController
{
    public function refresh(string $id): ResponseInterface
    {
        return $this->onTop($id, function (Title $top): ResponseInterface {
            $review = service('titleReview');

            if (! $review->canRefresh()) {
                return $this->notFound();
            }

            return $review->refresh($top)
                ? $this->response->setStatusCode(202)
                : Problem::response(409, 'nothing_to_refresh', lang('Browse.title.refreshNothing'));
        });
    }

    /** Who may scan is decided by LibraryAccess. */
    public function scan(string $id): ResponseInterface
    {
        return $this->onTop($id, function (Title $top): ResponseInterface {
            $queued = service('libraryAccess')->scan($this->actor(), (int) $top->libraryId);

            return $this->response->setStatusCode(202)->setJSON(['queued' => $queued]);
        });
    }

    /**
     * Runs the action for the movie or show of a title the account may see.
     *
     * @param Closure(Title): ResponseInterface $action
     */
    private function onTop(string $id, Closure $action): ResponseInterface
    {
        return $this->handle(function () use ($id, $action): ResponseInterface {
            $catalog = service('catalog');
            $title   = $catalog->find($this->actor(), $this->id($id));
            $top     = $title === null ? null : $catalog->top($title);

            return $top === null ? $this->notFound() : $action($top);
        });
    }

    private function notFound(): ResponseInterface
    {
        return Problem::response(404, 'not_found', lang('Browse.error.notFound'));
    }
}
