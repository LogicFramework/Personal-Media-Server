<?php

declare(strict_types=1);

namespace Modules\Activity\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DateTimeZone;
use Modules\Activity\Config\Services;
use Modules\Activity\Services\ActivityException;
use Modules\Activity\Services\ProfileList;
use Modules\Identity\Controllers\Api\ApiController;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Profile;
use Modules\Library\Services\Actor;

/**
 * Activity of the selected profile (docs/API.md). The routes require one.
 */
class ActivityController extends ApiController
{
    private const PER_PAGE     = 50;
    private const MAX_PER_PAGE = 200;

    public function continueWatching(): ResponseInterface
    {
        return $this->page(
            fn (int $page, int $perPage): array => Services::viewing()->continueWatching($this->actor(), $this->profile()->id, $page, $perPage),
        );
    }

    public function history(): ResponseInterface
    {
        return $this->page(
            fn (int $page, int $perPage): array => Services::viewing()->history($this->actor(), $this->profile()->id, $page, $perPage),
        );
    }

    public function favorites(): ResponseInterface
    {
        return $this->listed(ProfileList::Favorites);
    }

    public function watchlist(): ResponseInterface
    {
        return $this->listed(ProfileList::Watchlist);
    }

    public function addFavorite(string $titleId): ResponseInterface
    {
        return $this->keep(ProfileList::Favorites, $titleId, true);
    }

    public function removeFavorite(string $titleId): ResponseInterface
    {
        return $this->keep(ProfileList::Favorites, $titleId, false);
    }

    public function addToWatchlist(string $titleId): ResponseInterface
    {
        return $this->keep(ProfileList::Watchlist, $titleId, true);
    }

    public function removeFromWatchlist(string $titleId): ResponseInterface
    {
        return $this->keep(ProfileList::Watchlist, $titleId, false);
    }

    public function state(string $titleId): ResponseInterface
    {
        return $this->activity(fn (): ResponseInterface => $this->response->setJSON(
            Services::viewing()->state($this->actor(), $this->profile()->id, (int) $titleId),
        ));
    }

    public function next(string $titleId): ResponseInterface
    {
        return $this->activity(function () use ($titleId): ResponseInterface {
            $given  = $this->request->getGet('media_file_id');
            $fileId = $this->number($given);

            if ($given !== null && $fileId === null) {
                return Problem::response(422, 'validation_failed', lang('Activity.error.validation'), [
                    'media_file_id' => lang('Activity.error.mediaFile'),
                ]);
            }

            $profile = $this->profile();

            return $this->response->setJSON([
                'data'     => Services::viewing()->next($this->actor(), $profile->id, (int) $titleId, $fileId),
                'autoplay' => $profile->autoplayNext,
            ]);
        });
    }

    public function markWatched(string $titleId): ResponseInterface
    {
        return $this->activity(function () use ($titleId): ResponseInterface {
            Services::watchProgress()->markWatched($this->actor(), $this->profile()->id, (int) $titleId);

            return $this->noContent();
        });
    }

    public function clearWatched(string $titleId): ResponseInterface
    {
        return $this->activity(function () use ($titleId): ResponseInterface {
            Services::watchProgress()->clearWatched($this->actor(), $this->profile()->id, (int) $titleId);

            return $this->noContent();
        });
    }

    private function listed(ProfileList $list): ResponseInterface
    {
        return $this->page(function (int $page, int $perPage) use ($list): array {
            $entries = Services::profileLists()->entries($this->actor(), $this->profile()->id, $list);
            $data    = array_map(
                static fn (array $entry): array => [
                    'title' => [
                        'id'             => $entry['context']->title->id,
                        'kind'           => $entry['context']->title->kind->value,
                        'name'           => $entry['context']->title->name,
                        'year'           => $entry['context']->title->year,
                        'season_number'  => null,
                        'episode_number' => null,
                        'show'           => null,
                    ],
                    'added_at' => (new DateTimeImmutable($entry['addedAt']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                ],
                array_slice($entries, ($page - 1) * $perPage, $perPage),
            );

            return ['data' => $data, 'total' => count($entries)];
        });
    }

    private function keep(ProfileList $list, string $titleId, bool $listed): ResponseInterface
    {
        return $this->activity(function () use ($list, $titleId, $listed): ResponseInterface {
            Services::profileLists()->set($this->actor(), $this->profile()->id, $list, (int) $titleId, $listed);

            return $this->noContent();
        });
    }

    private function actor(): Actor
    {
        $account = $this->account();

        return new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }

    private function profile(): Profile
    {
        // The route filter guarantees a selected profile.
        return service('activeProfile')->current($this->account());
    }

    /**
     * @param Closure(int, int): array{data: list<array<string, mixed>>, total: int} $list
     */
    private function page(Closure $list): ResponseInterface
    {
        $page    = $this->number($this->request->getGet('page')) ?? 1;
        $perPage = min(self::MAX_PER_PAGE, $this->number($this->request->getGet('per_page')) ?? self::PER_PAGE);
        $result  = $list($page, $perPage);

        return $this->response->setJSON([
            'data' => $result['data'],
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $result['total']],
        ]);
    }

    /** A positive whole number from the query string, or null. */
    private function number(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9]\d{0,8}$/D', $value) === 1 ? (int) $value : null;
    }

    /**
     * @param Closure(): ResponseInterface $action
     */
    private function activity(Closure $action): ResponseInterface
    {
        try {
            return $action();
        } catch (ActivityException $e) {
            return $e->errorCode === 'notListable'
                ? Problem::response(422, 'validation_failed', $e->getMessage())
                : Problem::response(404, 'not_found', $e->getMessage());
        }
    }
}
