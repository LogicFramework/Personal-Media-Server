<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Identity\Tests\Support\SignedInApp;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\MatchState;
use Modules\Metadata\Tests\Support\CorrectionTestCase;

/**
 * The files to look at, and saying what one is, as an app does it (REC-06).
 *
 * @internal
 */
final class FileApiTest extends CorrectionTestCase
{
    use SignedInApp;

    private const LONG_ID = '99999999999999999999';

    public function testListsFilesWaitingAndIgnored(): void
    {
        $this->film('Star Wars (1977).mkv', 'one');
        $this->film('Open Road (1999).mkv', 'two');
        $this->film('Trailer (2000).mkv', 'three');
        $library = $this->films();
        $road    = $this->fileId('Open Road (1999).mkv');
        service('fileMatching')->decide($road, MatchState::Review);
        service('fileMatching')->decide($this->fileId('Star Wars (1977).mkv'), MatchState::Review);
        service('fileMatching')->decide($this->fileId('Trailer (2000).mkv'), MatchState::Ignored);
        $token = $this->app($this->admin);

        $first = $this->read200($token, 'admin/files?per_page=1');

        $this->assertSame(
            [
                'data' => [[
                    'id'           => $road,
                    'library_id'   => $library->id,
                    'library_name' => 'Films',
                    'path'         => 'Open Road (1999).mkv',
                    'status'       => 'present',
                    'state'        => 'review',
                ]],
                'meta' => ['page' => 1, 'per_page' => 1, 'total' => 2, 'counts' => ['review' => 2, 'ignored' => 1]],
            ],
            $first,
        );
        $second = $this->read200($token, 'admin/files?per_page=1&page=2');
        $this->assertSame(['Star Wars (1977).mkv'], array_column($second['data'], 'path'));

        $ignored = $this->read200($token, 'admin/files?state=ignored');
        $this->assertSame(['Trailer (2000).mkv'], array_column($ignored['data'], 'path'));
        $this->assertSame(1, $ignored['meta']['total']);

        // Anything else is as if not given.
        foreach (['state=manual', 'state[]=ignored'] as $query) {
            $this->assertSame(2, $this->read200($token, 'admin/files?' . $query)['meta']['total']);
        }
    }

    public function testSaysWhatAFileIs(): void
    {
        $this->film('Open Road (1999).mkv');
        $library = $this->films();
        $file    = $this->fileId('Open Road (1999).mkv');
        $token   = $this->app($this->admin);

        $response = $this->asApp($token, 'POST', "admin/files/{$file}/movie", ['name' => 'Star Wars', 'year' => 1977, 'part' => 2]);

        $response->assertStatus(200);
        $title = (int) $this->db->table('titles')->where('recognized_name', 'Star Wars')->get()->getRowArray()['id'];
        $this->assertSame(['title_id' => $title], $this->json($response));
        $this->assertSame('manual', $this->state($file));
        $this->assertSame(2, (int) $this->db->table('title_files')->where('media_file_id', $file)->get()->getRowArray()['part_number']);
        $this->assertSame([['action' => 'movie', 'file_id' => $file]], $this->corrections());

        $this->assertSame(
            [
                'id'           => $file,
                'library_id'   => $library->id,
                'library_name' => 'Films',
                'path'         => 'Open Road (1999).mkv',
                'status'       => 'present',
                'state'        => 'manual',
                'library_kind' => 'movies',
                'folder'       => 'main:films',
                'parsed'       => ['kind' => 'movie', 'title' => 'Open Road', 'year' => 1999, 'season' => null, 'episodes' => [], 'part' => null],
                'played_by'    => [['id' => $title, 'kind' => 'movie', 'name' => 'Star Wars', 'year' => 1977, 'season' => null, 'episode' => null, 'show' => null]],
            ],
            $this->read200($token, "admin/files/{$file}"),
        );

        // Without a part it is the first, and without a year the only movie of that name.
        $this->asApp($token, 'POST', "admin/files/{$file}/movie", ['name' => 'Star Wars'])->assertStatus(200);
        $this->assertSame([$title], $this->titlesOf($file));
        $this->assertSame(1, (int) $this->db->table('title_files')->where('media_file_id', $file)->get()->getRowArray()['part_number']);
    }

    public function testSaysWhichEpisodesAFileHolds(): void
    {
        $this->media->file('root/tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv', 'episode');
        $this->library('Shows', LibraryKind::Shows, 'tv');
        $file  = $this->fileId('Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv');
        $token = $this->app($this->admin);

        $response = $this->asApp(
            $token,
            'POST',
            "admin/files/{$file}/episodes",
            ['name' => 'Game of Thrones', 'year' => 2011, 'season' => 1, 'episodes' => [3, 4]],
        );

        $response->assertStatus(200);
        $show = (int) $this->db->table('titles')->where('kind', 'show')->get()->getRowArray()['id'];
        $this->assertSame(['title_id' => $show], $this->json($response));
        $this->assertSame('manual', $this->state($file));
        $this->assertSame([['action' => 'episodes', 'file_id' => $file]], $this->corrections());

        $details = $this->read200($token, "admin/files/{$file}");
        $this->assertSame('episode', $details['parsed']['kind']);
        $this->assertSame([1], $details['parsed']['episodes']);
        $this->assertSame(['episode', 'episode'], array_column($details['played_by'], 'kind'));
        $this->assertSame([1, 1], array_column($details['played_by'], 'season'));
        $this->assertSame([3, 4], array_column($details['played_by'], 'episode'));
        $this->assertSame(['id' => $show, 'name' => 'Game of Thrones'], $details['played_by'][0]['show']);
    }

    public function testIgnoresAndRecognizesAgain(): void
    {
        $this->film('Star Wars (1977).mkv', 'the film');
        $this->films();
        $file  = $this->fileId('Star Wars (1977).mkv');
        $token = $this->app($this->admin);

        $this->asApp($token, 'POST', "admin/files/{$file}/ignore")->assertStatus(204);

        $this->assertSame('ignored', $this->state($file));
        $this->assertSame([], $this->titlesOf($file));
        $this->dontSeeInDatabase('jobs', ['type' => 'catalog_link', 'status' => 'queued']);

        $this->asApp($token, 'POST', "admin/files/{$file}/recognize")->assertStatus(204);

        $this->assertSame('pending', $this->state($file));
        $this->seeInDatabase('jobs', ['type' => 'catalog_link', 'status' => 'queued']);
        $this->assertSame(['ignore', 'recognize_again'], array_column($this->corrections(), 'action'));
        $this->assertSame('the film', file_get_contents($this->media->path . '/root/films/Star Wars (1977).mkv'));
    }

    public function testRefusals(): void
    {
        $this->film('Star Wars (1977).mkv', 'one');
        $this->media->file('root/tv/Show (2011)/Season 1/Show - S01E01.mkv', 'two');
        $this->films();
        $this->library('Shows', LibraryKind::Shows, 'tv');
        $movie   = $this->fileId('Star Wars (1977).mkv');
        $episode = $this->fileId('Show (2011)/Season 1/Show - S01E01.mkv');
        $token   = $this->app($this->admin);
        $held    = ['name' => 'Show', 'season' => 1, 'episodes' => [2]];

        foreach (
            [
                ['year', $movie, 'movie', ['name' => 'Mine', 'year' => 'x']],
                ['year', $movie, 'movie', ['name' => 'Mine', 'year' => '1977']],
                ['part', $movie, 'movie', ['name' => 'Mine', 'part' => '2']],
                ['name', $movie, 'movie', ['name' => ['Mine']]],
                ['year', $episode, 'episodes', ['year' => 1977.5] + $held],
                ['episodes', $episode, 'episodes', ['episodes' => []] + $held],
                ['episodes', $episode, 'episodes', ['episodes' => [2, '3']] + $held],
                ['episodes', $episode, 'episodes', ['episodes' => '3-4'] + $held],
                ['episodes', $episode, 'episodes', ['episodes' => ['a' => 3]] + $held],
                ['episodes', $episode, 'episodes', ['season' => '1'] + $held],
                ['episodes', $episode, 'episodes', ['name' => 'Show', 'episodes' => [2]]],
                ['kind', $episode, 'movie', ['name' => 'Mine']],
                ['kind', $movie, 'episodes', $held],
            ] as [$field, $file, $action, $body]
        ) {
            $response = $this->asApp($token, 'POST', "admin/files/{$file}/{$action}", $body);

            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame([$field], array_keys($this->json($response)['errors']), json_encode($body));
        }

        foreach (['999', self::LONG_ID, '0'] as $id) {
            $this->assertProblem($this->asApp($token, 'GET', 'admin/files/' . $id), 404, 'not_found');

            foreach (['movie', 'episodes', 'ignore', 'recognize'] as $action) {
                $this->assertProblem($this->asApp($token, 'POST', "admin/files/{$id}/{$action}", $held), 404, 'not_found');
            }
        }

        $this->assertSame([], $this->corrections());
        $this->assertSame(['matched', 'matched'], [$this->state($movie), $this->state($episode)]);
    }

    public function testOnlyAdministrators(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->films();
        $file = $this->fileId('Star Wars (1977).mkv');

        foreach ([[$this->member, 'android'], [$this->admin, 'webos']] as [$account, $platform]) {
            $token = $this->app($account, $platform);

            foreach (
                [
                    ['GET', 'admin/files'],
                    ['GET', "admin/files/{$file}"],
                    ['POST', "admin/files/{$file}/movie"],
                    ['POST', "admin/files/{$file}/episodes"],
                    ['POST', "admin/files/{$file}/ignore"],
                    ['POST', "admin/files/{$file}/recognize"],
                ] as [$method, $path]
            ) {
                $this->assertProblem($this->asApp($token, $method, $path), 403, 'forbidden');
            }
        }

        $this->assertSame('matched', $this->state($file));
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('devices');
    }

    /** @return list<array<string, mixed>> what each recorded correction says */
    private function corrections(): array
    {
        $rows = $this->db->table('audit_events')->where('event', 'catalog.corrected')->orderBy('id')->get()->getResultArray();

        return array_map(static fn (array $row): array => json_decode($row['context'], true), $rows);
    }

    /** @param array<array-key, mixed>|null $body */
    private function asApp(string $token, string $method, string $path, ?array $body = null): TestResponse
    {
        return $this->bearer($token, $method, 'api/v1/' . $path, $body);
    }

    /** @return array<string, mixed> */
    private function read200(string $token, string $path): array
    {
        $response = $this->asApp($token, 'GET', $path);
        $response->assertStatus(200);

        return $this->json($response);
    }
}
