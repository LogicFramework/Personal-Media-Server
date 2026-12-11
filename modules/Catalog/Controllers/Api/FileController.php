<?php

declare(strict_types=1);

namespace Modules\Catalog\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Catalog\Services\Title;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Services\FileDetail;
use Modules\Library\Services\MatchState;

/**
 * The files to look at, and saying what one is (REC-06), for apps. The routes
 * require an administrator.
 */
class FileController extends CorrectionApiController
{
    public function index(): ResponseInterface
    {
        $files            = service('fileMatching');
        $state            = $this->request->getGet('state') === MatchState::Ignored->value ? MatchState::Ignored : MatchState::Review;
        [$page, $perPage] = $this->paging();
        $counts           = [
            MatchState::Review->value  => $files->countInState(MatchState::Review),
            MatchState::Ignored->value => $files->countInState(MatchState::Ignored),
        ];

        return $this->paged(
            array_map($this->describe(...), $files->inState($state, $perPage, ($page - 1) * $perPage)),
            $page,
            $perPage,
            $counts[$state->value],
            ['counts' => $counts],
        );
    }

    public function show(string $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $corrections = service('catalogCorrection');
            $file        = $corrections->file($this->id($id));

            return $this->response->setJSON($this->describe($file) + [
                'library_kind' => $file->libraryKind->value,
                'folder'       => $file->folder,
                'parsed'       => $file->parsed === null ? null : $this->describeName($file->parsed),
                'played_by'    => array_map(
                    fn (array $played): array => $this->describePlayed($played['title'], $played['show']),
                    $corrections->playedBy($file->id),
                ),
            ]);
        });
    }

    public function movie(string $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $body = $this->body();

            return $this->response->setJSON(['title_id' => service('fileCorrections')->movie(
                $this->actor()->userId,
                $this->id($id),
                $this->text($body, 'name'),
                $this->whole($body['year'] ?? null),
                $this->whole($body['part'] ?? null) ?? 1,
                $this->request->getIPAddress(),
            )]);
        });
    }

    public function episodes(string $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $body = $this->body();

            return $this->response->setJSON(['title_id' => service('fileCorrections')->episodes(
                $this->actor()->userId,
                $this->id($id),
                $this->text($body, 'name'),
                $this->whole($body['year'] ?? null),
                $this->whole($body['season'] ?? null) ?? -1,
                $this->numbers($body['episodes'] ?? null),
                $this->request->getIPAddress(),
            )]);
        });
    }

    public function ignore(string $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            service('fileCorrections')->ignore($this->actor()->userId, $this->id($id), $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    public function recognize(string $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            service('fileCorrections')->recognizeAgain($this->actor()->userId, $this->id($id), $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    /**
     * @return array{id: int, library_id: int, library_name: string, path: string, status: string, state: string}
     */
    private function describe(FileDetail $file): array
    {
        return [
            'id'           => $file->id,
            'library_id'   => $file->libraryId,
            'library_name' => $file->libraryName,
            'path'         => $file->relativePath,
            'status'       => $file->status,
            'state'        => $file->state->value,
        ];
    }

    /**
     * @return array{kind: string, title: string|null, year: int|null, season: int|null, episodes: list<int>, part: int|null}
     */
    private function describeName(ParsedName $name): array
    {
        return [
            'kind'     => $name->kind->value,
            'title'    => $name->title,
            'year'     => $name->year,
            'season'   => $name->season,
            'episodes' => $name->episodes,
            'part'     => $name->part,
        ];
    }

    /**
     * A movie or an episode the file plays.
     *
     * @return array<string, mixed>
     */
    private function describePlayed(Title $title, ?Title $show): array
    {
        return [
            'id'      => $title->id,
            'kind'    => $title->kind->value,
            'name'    => $title->name,
            'year'    => $title->releaseYear(),
            'season'  => $title->seasonNumber,
            'episode' => $title->episodeNumber,
            'show'    => $show === null ? null : ['id' => $show->id, 'name' => $show->name],
        ];
    }

    /** A number of a body: null when not given, -1, which the service refuses, when it is no whole number. */
    private function whole(mixed $value): ?int
    {
        return $value === null || is_int($value) ? $value : -1;
    }

    /**
     * @return list<int> empty, which the service refuses, when it is not a list of whole numbers
     */
    private function numbers(mixed $value): array
    {
        return is_array($value) && array_is_list($value) && array_filter($value, is_int(...)) === $value ? $value : [];
    }
}
