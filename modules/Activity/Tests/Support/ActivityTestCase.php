<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Support;

use CodeIgniter\I18n\Time;
use CodeIgniter\Test\TestResponse;
use Config\Database;
use Config\Services;
use Modules\Catalog\Repositories\TitleRepository;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Library;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * Scanned files with their catalog titles, played through the real endpoints.
 * Every file is ten minutes long.
 */
abstract class ActivityTestCase extends SessionTestCase
{
    protected const DURATION = 600_000;

    private int $names = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Time::setTestNow('2026-12-05 12:00:00', 'UTC');
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['catalog', 'fileMatching', 'watchProgress', 'viewing', 'continueList', 'watchHistory', 'nextUp', 'moveActivity'] as $name) {
            Services::resetSingle($name);
        }
    }

    protected function titles(): TitleRepository
    {
        return new TitleRepository(Database::connect());
    }

    /** @return array{id: int, file: int} a movie with one file */
    protected function movie(string $name, ?Library $library = null): array
    {
        $library ??= $this->films;
        $id   = $this->titles()->insert($library->id, TitleKind::Movie, strtolower($name), $name, 2001);
        $file = $this->mediaFile($name . '.mp4', library: $library);
        $this->titles()->linkFile($file, [$id], 1, null);

        return ['id' => $id, 'file' => $file];
    }

    /**
     * @param list<string> $groups "season x episode"; episodes joined by "+" share a file
     *
     * @return array{id: int, seasons: array<int, int>, episodes: array<string, int>, files: array<string, int>}
     */
    protected function show(string $name, array $groups): array
    {
        $id      = $this->titles()->insert($this->films->id, TitleKind::Show, strtolower($name), $name, null);
        $seasons = $episodes = $files = [];

        foreach ($groups as $group) {
            $codes = explode('+', $group);
            $ids   = [];

            foreach ($codes as $code) {
                [$season, $number] = array_map(intval(...), explode('x', $code));
                $seasons[$season]  = $this->titles()->season($id, $season);
                $ids[]             = $episodes[$code] = $this->titles()->episode($seasons[$season], $season, $number, '', '');
            }

            $file = $this->mediaFile($name . ' ' . ++$this->names . '.mp4');
            $this->titles()->linkFile($file, $ids, 1, null);

            foreach ($codes as $code) {
                $files[$code] = $file;
            }
        }

        return ['id' => $id, 'seasons' => $seasons, 'episodes' => $episodes, 'files' => $files];
    }

    /** The token of a new playback session of a file for the profile selected now. */
    protected function token(int $fileId): string
    {
        return explode('/', $this->started($fileId)['url'])[2];
    }

    /** A request of a player: JSON, no cookie, no CSRF token. */
    protected function playerRequest(string $token, string $body): TestResponse
    {
        $session           = $this->session;
        $this->session     = [];
        $this->headers     = ['Content-Type' => 'application/json'];
        $this->requestBody = $body;

        try {
            return $this->send('POST', "stream/{$token}/progress");
        } finally {
            $this->session = $session;
        }
    }

    protected function report(string $token, int $positionMs, string $state = 'playing'): void
    {
        $this->playerRequest($token, json_encode(['position_ms' => $positionMs, 'state' => $state], JSON_THROW_ON_ERROR))
            ->assertStatus(204);
    }

    /** Plays a file to a position as the profile selected now, a minute after what came before. */
    protected function watch(int $fileId, int $positionMs): void
    {
        $this->travel(60);
        $this->report($this->token($fileId), $positionMs);
    }

    /** @return array<string, mixed> */
    protected function read(string $path): array
    {
        $response = $this->api('GET', 'api/v1/' . $path);
        $response->assertStatus(200);

        return $this->json($response);
    }

    /** @return list<array{int, string, int}> title id, kind and position of continue watching */
    protected function continueList(): array
    {
        return array_map(
            static fn (array $e): array => [$e['title']['id'], $e['kind'], $e['position_ms']],
            $this->read('continue-watching')['data'],
        );
    }

    /** @return list<array<string, mixed>> */
    protected function progressRows(): array
    {
        return $this->db->table('playback_progress')->orderBy('profile_id')->orderBy('title_id')->get()->getResultArray();
    }
}
