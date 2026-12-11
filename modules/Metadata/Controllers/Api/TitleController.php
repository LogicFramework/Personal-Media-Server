<?php

declare(strict_types=1);

namespace Modules\Metadata\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Catalog\Controllers\Api\CorrectionApiController;
use Modules\Catalog\Services\CorrectionException;
use Modules\Catalog\Services\Title;
use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Exceptions\MetadataException;

/**
 * Which record a movie or show is, and what it is called, for apps (REC-05,
 * REC-06). The routes require an administrator.
 */
class TitleController extends CorrectionApiController
{
    private const MAX_QUERY = 200;

    /** What waits for a person to choose its record. */
    public function review(): ResponseInterface
    {
        $queue            = service('reviewQueue');
        [$page, $perPage] = $this->paging();
        $data             = [];

        foreach ($queue->items($perPage, ($page - 1) * $perPage) as $item) {
            $data[] = [
                'id'         => $item->title->id,
                'kind'       => $item->title->kind->value,
                'name'       => $item->title->name,
                'year'       => $item->title->releaseYear(),
                'reason'     => $item->reason,
                'candidates' => array_map($this->candidate(...), $item->candidates),
            ];
        }

        return $this->paged($data, $page, $perPage, $queue->count());
    }

    public function index(): ResponseInterface
    {
        [$page, $perPage] = $this->paging();
        $found            = service('titleReview')->find($this->actor(), $this->given('q'));
        $shown            = array_slice($found, ($page - 1) * $perPage, $perPage);
        $matches          = service('metadataRepository')->matches(array_map(static fn (Title $t): int => $t->id, $shown));

        return $this->paged(
            array_map(static fn (Title $title): array => [
                'id'           => $title->id,
                'kind'         => $title->kind->value,
                'name'         => $title->name,
                'year'         => $title->releaseYear(),
                'state'        => $title->metadataState->value,
                'match_locked' => $title->matchLocked,
                'tmdb_id'      => $title->tmdbId,
                'reason'       => $matches[$title->id]['reason'] ?? null,
            ], $shown),
            $page,
            $perPage,
            count($found),
        );
    }

    public function show(string $id): ResponseInterface
    {
        return $this->onTitle($id, function (Title $title): ResponseInterface {
            $review = service('titleReview');
            $match  = service('metadataRepository')->matches([$title->id])[$title->id] ?? null;
            $files  = [];

            foreach ($review->filesOf($title) as $fileId => $name) {
                $files[] = ['id' => $fileId, 'name' => $name];
            }

            return $this->response->setJSON([
                'title' => [
                    'id'           => $title->id,
                    'kind'         => $title->kind->value,
                    'name'         => $title->name,
                    'year'         => $title->releaseYear(),
                    'overview'     => $title->overview,
                    'state'        => $title->metadataState->value,
                    'match_locked' => $title->matchLocked,
                    'tmdb_id'      => $title->tmdbId,
                ],
                'files'      => $files,
                'reason'     => $match['reason'] ?? null,
                'candidates' => array_map($this->candidate(...), $match['candidates'] ?? []),
                'can_search' => $review->canRefresh(),
            ]);
        });
    }

    /** Records TMDB has for a text; one page. */
    public function search(string $id): ResponseInterface
    {
        return $this->onTitle($id, function (Title $title): ResponseInterface {
            if (! service('titleReview')->canRefresh()) {
                return Problem::response(409, 'tmdb_not_configured', lang('Metadata.cli.noToken'));
            }

            $query = mb_substr(trim($this->given('q')), 0, self::MAX_QUERY);
            $year  = $this->given('year');

            try {
                $results = service('titleCorrections')->search(
                    $title,
                    $query === '' ? $title->name : $query,
                    preg_match('/^\d{4}$/D', $year) === 1 ? (int) $year : null,
                );
            } catch (MetadataException) {
                return Problem::response(502, 'metadata_unavailable', lang('Metadata.web.unreachable'));
            }

            $data = array_map(fn (SearchResult $result): array => $this->candidate([
                'tmdb_id'       => $result->id,
                'name'          => $result->name,
                'original_name' => $result->originalName,
                'year'          => $result->year,
                'overview'      => $result->overview,
            ]), $results);

            return $this->paged($data, 1, count($data), count($data));
        });
    }

    public function choose(string $id): ResponseInterface
    {
        return $this->onTitle($id, function (Title $title): ResponseInterface {
            service('titleReview')->choose(
                $this->actor()->userId,
                $title->id,
                $this->identifier('tmdb_id'),
                $this->request->getIPAddress(),
            );

            return $this->noContent();
        });
    }

    public function merge(string $id): ResponseInterface
    {
        return $this->onTitle($id, function (Title $title): ResponseInterface {
            $into = $this->identifier('into');
            service('titleReview')->merge($this->actor()->userId, $title->id, $into, $this->request->getIPAddress());

            return $this->response->setJSON(['title_id' => $into]);
        });
    }

    public function withoutRecord(string $id): ResponseInterface
    {
        return $this->onTitle($id, function (Title $title): ResponseInterface {
            service('titleReview')->withoutRecord($this->actor()->userId, $title->id, $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    public function automatic(string $id): ResponseInterface
    {
        return $this->onTitle($id, function (Title $title): ResponseInterface {
            service('titleReview')->automatic($this->actor()->userId, $title->id, $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    public function edit(string $id): ResponseInterface
    {
        return $this->onTitle($id, function (Title $title): ResponseInterface {
            $body = $this->body();

            $overview = $body['overview'] ?? null;

            if ($overview !== null && ! is_string($overview)) {
                throw new CorrectionException('overview');
            }

            // What is not given stays as it is, and so is not locked.
            service('titleReview')->edit(
                $this->actor()->userId,
                $title->id,
                array_key_exists('name', $body) ? $this->text($body, 'name') : null,
                $overview,
                $this->request->getIPAddress(),
            );

            return $this->noContent();
        });
    }

    /**
     * Runs the action for the movie or show of the address; anything else is not found.
     *
     * @param Closure(Title): ResponseInterface $action
     */
    private function onTitle(string $id, Closure $action): ResponseInterface
    {
        return $this->handle(function () use ($id, $action): ResponseInterface {
            $title = service('titleReview')->title($this->actor(), $this->id($id));

            return $title === null
                ? Problem::response(404, 'not_found', lang('Catalog.correction.errors.unknownTitle'))
                : $action($title);
        });
    }

    /** A whole number of the body; 0, which the service refuses, for anything else. */
    private function identifier(string $key): int
    {
        $value = $this->body()[$key] ?? null;

        return is_int($value) ? $value : 0;
    }

    private function given(string $name): string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array{tmdb_id: int, name: string, original_name: string|null, year: int|null, overview: string|null}
     */
    private function candidate(array $record): array
    {
        return [
            'tmdb_id'       => (int) $record['tmdb_id'],
            'name'          => (string) $record['name'],
            'original_name' => $record['original_name'] ?? null,
            'year'          => $record['year'] ?? null,
            'overview'      => $record['overview'] ?? null,
        ];
    }
}
