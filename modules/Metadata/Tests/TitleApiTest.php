<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Catalog\Services\CatalogCorrection;
use Modules\Catalog\Services\CorrectionException;
use Modules\Identity\Tests\Support\SignedInApp;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\Actor;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Jobs\FetchMetadataJob;
use Modules\Metadata\Tests\Support\CorrectionTestCase;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * Matching, editing, refreshing and rescanning titles, as an app does it
 * (REC-05, REC-06).
 *
 * @internal
 */
final class TitleApiTest extends CorrectionTestCase
{
    use SignedInApp;

    private const LONG_ID = '99999999999999999999';

    /** Stands in for the catalog on every request once set. */
    private ?CatalogCorrection $edits = null;

    public function testReviewQueueAndFindByName(): void
    {
        $this->film('Open Road (1999).mkv');
        $this->tmdb->movie(21, 'Open Water', '1999-01-01');
        $this->films();
        $title = (int) $this->movie('Open Road')['id'];
        $token = $this->app($this->admin);

        $queue = $this->read200($token, 'admin/review');

        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 1], $queue['meta']);
        $item = $queue['data'][0];
        $this->assertSame(['id', 'kind', 'name', 'year', 'reason', 'candidates'], array_keys($item));
        $this->assertSame([$title, 'movie', 'Open Road', 1999], [$item['id'], $item['kind'], $item['name'], $item['year']]);
        $this->assertSame(
            [['tmdb_id' => 21, 'name' => 'Open Water', 'original_name' => 'Open Water', 'year' => 1999, 'overview' => 'Overview.']],
            $item['candidates'],
        );

        $past = $this->read200($token, 'admin/review?page=2&per_page=1');
        $this->assertSame([[], 1], [$past['data'], $past['meta']['total']]);

        $found = $this->read200($token, 'admin/titles?q=+open+');

        $this->assertSame(1, $found['meta']['total']);
        $this->assertSame(
            [[
                'id'           => $title,
                'kind'         => 'movie',
                'name'         => 'Open Road',
                'year'         => 1999,
                'state'        => 'review',
                'match_locked' => false,
                'tmdb_id'      => null,
                'reason'       => $item['reason'],
            ]],
            $found['data'],
        );

        foreach (['', '?q=', '?q=zzzz', '?q[]=open'] as $query) {
            $this->assertSame([], $this->read200($token, 'admin/titles' . $query)['data'], $query);
        }
    }

    public function testShowsATitleWithItsFilesAndCandidates(): void
    {
        $this->film('Open Road (1999).mkv');
        $this->media->file('root/tv/Show (2011)/Season 1/Show - S01E01.mkv', 'episode');
        $this->tmdb->movie(21, 'Open Water', '1999-01-01');
        $this->films();
        $this->library('Shows', LibraryKind::Shows, 'tv');
        $title = (int) $this->movie('Open Road')['id'];
        $token = $this->app($this->admin);

        $match = $this->read200($token, "admin/titles/{$title}/match");

        $this->assertSame(['title', 'files', 'reason', 'candidates', 'can_search'], array_keys($match));
        $this->assertSame(
            [
                'id'           => $title,
                'kind'         => 'movie',
                'name'         => 'Open Road',
                'year'         => 1999,
                'overview'     => null,
                'state'        => 'review',
                'match_locked' => false,
                'tmdb_id'      => null,
            ],
            $match['title'],
        );
        $this->assertSame([['id' => $this->fileId('Open Road (1999).mkv'), 'name' => 'Open Road (1999).mkv']], $match['files']);
        $this->assertSame([21], array_column($match['candidates'], 'tmdb_id'));
        $this->assertTrue($match['can_search']);

        $show = (int) $this->db->table('titles')->where('kind', 'show')->get()->getRowArray()['id'];
        $this->assertSame(['Show - S01E01.mkv'], array_column($this->read200($token, "admin/titles/{$show}/match")['files'], 'name'));

        config(Metadata::class)->tmdbToken = '';
        $this->assertFalse($this->read200($token, "admin/titles/{$title}/match")['can_search']);

        $season  = (int) $this->db->table('titles')->where('kind', 'season')->get()->getRowArray()['id'];
        $episode = (int) $this->db->table('titles')->where('kind', 'episode')->get()->getRowArray()['id'];

        foreach ([$season, $episode, 999999, 0, self::LONG_ID] as $id) {
            foreach (
                [
                    ['GET', "admin/titles/{$id}/match", null],
                    ['GET', "admin/titles/{$id}/search", null],
                    ['POST', "admin/titles/{$id}/match", ['tmdb_id' => 21]],
                    ['POST', "admin/titles/{$id}/merge", ['into' => $title]],
                    ['POST', "admin/titles/{$id}/no-record", null],
                    ['POST', "admin/titles/{$id}/automatic", null],
                    ['PATCH', "admin/titles/{$id}", ['name' => 'Mine']],
                ] as [$method, $path, $body]
            ) {
                $this->assertProblem($this->asApp($token, $method, $path, $body), 404, 'not_found');
            }
        }

        $this->assertSame([], $this->corrections());
    }

    public function testSearchesTmdb(): void
    {
        $this->film('Open Road (1999).mkv');
        $this->tmdb->movie(21, 'Open Water', '1999-01-01');
        $this->films();
        $title = (int) $this->movie('Open Road')['id'];
        $token = $this->app($this->admin);

        $found = $this->read200($token, "admin/titles/{$title}/search?q=open+water&year=1980");

        $this->assertSame(
            [['tmdb_id' => 21, 'name' => 'Open Water', 'original_name' => 'Open Water', 'year' => 1999, 'overview' => 'Overview.']],
            $found['data'],
        );
        $this->assertSame(1, $found['meta']['total']);
        $this->assertSame(['open water', '1980'], $this->asked());

        // Without a text the title's own name; a year of other than four digits is left out.
        $this->read200($token, "admin/titles/{$title}/search?year=80");
        $this->assertSame(['Open Road', null], $this->asked());

        $this->tmdb->api->down = true;
        $response              = $this->asApp($token, 'GET', "admin/titles/{$title}/search");
        $this->assertProblem($response, 502, 'metadata_unavailable');
        $this->assertSame(lang('Metadata.web.unreachable'), $this->json($response)['detail']);

        config(Metadata::class)->tmdbToken = '';
        $response                          = $this->asApp($token, 'GET', "admin/titles/{$title}/search");
        $this->assertProblem($response, 409, 'tmdb_not_configured');
        $this->assertSame(lang('Metadata.cli.noToken'), $this->json($response)['detail']);
    }

    public function testAChosenRecordIsLockedAndFetched(): void
    {
        $this->film('Open Road (1999).mkv');
        $this->tmdb->movie(21, 'Open Water', '1999-01-01');
        $this->films();
        $title = (int) $this->movie('Open Road')['id'];
        $token = $this->app($this->admin);
        $this->db->table('jobs')->truncate();

        foreach ([[], ['tmdb_id' => '21'], ['tmdb_id' => 0], ['tmdb_id' => 21.5]] as $body) {
            $response = $this->asApp($token, 'POST', "admin/titles/{$title}/match", $body);
            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame(['tmdb_id'], array_keys($this->json($response)['errors']), json_encode($body));
        }

        $this->asApp($token, 'POST', "admin/titles/{$title}/match", ['tmdb_id' => 21])->assertStatus(204);

        $this->assertTrue($this->read200($token, "admin/titles/{$title}/match")['title']['match_locked']);
        $this->assertSame(21, (int) $this->movie('Open Road')['tmdb_id']);
        $this->assertSame(1, $this->metadataJobs());
        $this->assertSame([['action' => 'record', 'title_id' => $title]], $this->corrections());

        $this->work();

        $this->assertChosen(21, 'Open Water');
    }

    public function testARecordHeldByAnotherTitleLeadsToMerging(): void
    {
        $this->film('Star Wars (1977).mkv', 'one');
        $this->film('Krieg der Sterne (1977).mkv', 'two');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['search/movie'] = Fixtures::page(Fixtures::searchMovie(11, 'Star Wars', '1977-05-25'));
        $this->films();
        $star  = (int) $this->movie('Star Wars')['id'];
        $other = (int) $this->movie('Krieg der Sterne')['id'];
        $file  = $this->fileId('Krieg der Sterne (1977).mkv');
        $token = $this->app($this->admin);

        $response = $this->asApp($token, 'POST', "admin/titles/{$other}/match", ['tmdb_id' => 11]);

        $this->assertProblem($response, 409, 'taken');
        $this->assertSame($star, $this->json($response)['title_id']);
        $this->assertSame([], $this->corrections());

        foreach ([[], ['into' => (string) $star], ['into' => $other], ['into' => 999999]] as $body) {
            $response = $this->asApp($token, 'POST', "admin/titles/{$other}/merge", $body);
            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame(['into'], array_keys($this->json($response)['errors']), json_encode($body));
        }

        $response = $this->asApp($token, 'POST', "admin/titles/{$other}/merge", ['into' => $star]);

        $response->assertStatus(200);
        $this->assertSame(['title_id' => $star], $this->json($response));
        $this->assertSame([$star], $this->titlesOf($file));
        $this->assertSame([['action' => 'merge', 'title_id' => $other]], $this->corrections());
    }

    public function testATitleThatWentAwayMeanwhileIsNotFound(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->films();
        $title = (int) $this->movie('Star Wars')['id'];
        $token = $this->app($this->admin);

        // Merged away or purged between the check of the address and the write.
        $this->edits = $this->createMock(CatalogCorrection::class);
        $this->edits->method('withoutRecord')->willThrowException(new CorrectionException('unknownTitle'));

        $this->assertProblem($this->asApp($token, 'POST', "admin/titles/{$title}/no-record"), 404, 'not_found');
        $this->assertSame([], $this->corrections());
    }

    public function testNoRecordAutomaticAndEdit(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->films();
        $title = (int) $this->movie('Star Wars')['id'];
        $token = $this->app($this->admin);
        $path  = "admin/titles/{$title}";

        // What is not given, or is null, stays and is not locked.
        $this->asApp($token, 'PATCH', $path, [])->assertStatus(204);
        $this->asApp($token, 'PATCH', $path, ['overview' => null])->assertStatus(204);
        $this->assertSame('[]', $this->movie('Star Wars')['locked_fields']);

        $overview = $this->movie('Star Wars')['overview'];
        $this->asApp($token, 'PATCH', $path, ['name' => 'A New Hope'])->assertStatus(204);

        $movie = $this->movie('Star Wars');
        $this->assertSame(['A New Hope', $overview], [$movie['name'], $movie['overview']]);
        $this->assertSame(['name'], json_decode($movie['locked_fields'], true));

        $this->asApp($token, 'PATCH', $path, ['overview' => 'Mine.'])->assertStatus(204);

        $movie = $this->movie('Star Wars');
        $this->assertSame(['A New Hope', 'Mine.'], [$movie['name'], $movie['overview']]);

        $response = $this->asApp($token, 'PATCH', $path, ['name' => '']);
        $this->assertProblem($response, 422, 'validation_failed');
        $this->assertSame(['name'], array_keys($this->json($response)['errors']));

        $this->asApp($token, 'POST', $path . '/no-record')->assertStatus(204);

        $movie = $this->movie('Star Wars');
        $this->assertSame(['none', null], [$movie['metadata_status'], $movie['tmdb_id']]);

        $this->asApp($token, 'POST', $path . '/automatic')->assertStatus(204);

        $this->assertSame('[]', $this->movie('Star Wars')['locked_fields']);
        $this->assertFalse($this->read200($token, $path . '/match')['title']['match_locked']);
        $this->assertSame(['edit', 'edit', 'edit', 'edit', 'no_record', 'automatic'], array_column($this->corrections(), 'action'));
        $this->assertSame([$title], array_values(array_unique(array_column($this->corrections(), 'title_id'))));
    }

    public function testAnEditHandsOverOnlyWhatTheAppGave(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->films();
        $title = (int) $this->movie('Star Wars')['id'];
        $token = $this->app($this->admin);
        $asked = [];

        // A value read before the write would undo what a metadata job wrote in
        // between, and lock the field.
        $this->edits = $this->createMock(CatalogCorrection::class);
        $this->edits->method('edit')->willReturnCallback(
            static function (int $id, ?string $name, ?string $overview) use (&$asked): void {
                $asked[] = [$id, $name, $overview];
            },
        );

        foreach ([['name' => 'A New Hope'], ['overview' => 'Mine.'], []] as $body) {
            $this->asApp($token, 'PATCH', "admin/titles/{$title}", $body)->assertStatus(204);
        }

        $this->assertSame([[$title, 'A New Hope', null], [$title, null, 'Mine.'], [$title, null, null]], $asked);
    }

    public function testADescriptionThatIsNoTextIsRefused(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->films();
        $title = (int) $this->movie('Star Wars')['id'];
        $token = $this->app($this->admin);

        foreach ([5, 0, true, false, ['Mine.'], ['text' => 'Mine.']] as $overview) {
            $response = $this->asApp($token, 'PATCH', "admin/titles/{$title}", ['name' => 'A New Hope', 'overview' => $overview]);

            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame(['overview'], array_keys($this->json($response)['errors']), json_encode($overview));
        }

        $this->assertSame('[]', $this->movie('Star Wars')['locked_fields']);
        $this->assertSame([], $this->corrections());
    }

    public function testRefresh(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->media->file('root/tv/Show (2011)/Season 1/Show - S01E01.mkv', 'episode');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->films();
        $this->library('Shows', LibraryKind::Shows, 'tv');
        $title = (int) $this->movie('Star Wars')['id'];
        $token = $this->app($this->admin);
        $this->db->table('jobs')->truncate();

        $this->asApp($token, 'POST', "admin/titles/{$title}/refresh")->assertStatus(202);
        $this->assertSame(1, $this->metadataJobs());

        // A season or episode stands for its show.
        $this->db->table('jobs')->truncate();
        $episode = (int) $this->db->table('titles')->where('kind', 'episode')->get()->getRowArray()['id'];
        $this->asApp($token, 'POST', "admin/titles/{$episode}/refresh")->assertStatus(202);
        $this->assertSame(1, $this->metadataJobs());

        foreach (['999999', self::LONG_ID] as $id) {
            $this->assertProblem($this->asApp($token, 'POST', "admin/titles/{$id}/refresh"), 404, 'not_found');
        }

        $this->asApp($token, 'POST', "admin/titles/{$title}/no-record")->assertStatus(204);
        $this->db->table('jobs')->truncate();

        $response = $this->asApp($token, 'POST', "admin/titles/{$title}/refresh");
        $this->assertProblem($response, 409, 'nothing_to_refresh');
        $this->assertSame(lang('Browse.title.refreshNothing'), $this->json($response)['detail']);

        config(Metadata::class)->tmdbToken = '';
        $this->assertProblem($this->asApp($token, 'POST', "admin/titles/{$title}/refresh"), 404, 'not_found');
        $this->assertSame(0, $this->metadataJobs());
    }

    public function testAManagerWhoIsNotAdministratorRescans(): void
    {
        $this->film('Star Wars (1977).mkv', 'one');
        $this->media->file('root/tv/Shared (2011)/Season 1/Shared - S01E01.mkv', 'two');
        $this->media->file('root/own/Open Road (1999).mkv', 'three');
        $this->media->file('root/hidden/Dune (1984).mkv', 'four');
        $admin = new Actor((int) $this->admin->id, true);
        $owner = new Actor((int) $this->member->id, false);
        service('libraryAccess')->grant($admin, $owner->userId, 'main', 'own');
        $own = service('libraryAccess')->create($owner, 'Mine', LibraryKind::Movies, null, 'main', 'own');
        $this->rescan($own);
        $shared = $this->films();
        $this->library('Hidden', LibraryKind::Movies, 'hidden');
        // The member sees the library of its own folder and the one granted to it, not the third.
        $this->restrictTo($this->member, [['scope' => 'library', 'scope_id' => $own->id], ['scope' => 'library', 'scope_id' => $shared->id]]);
        $token = $this->app($this->member);
        $this->db->table('jobs')->truncate();

        $road = (int) $this->movie('Open Road')['id'];
        $this->assertProblem(
            $this->asApp($token, 'POST', 'libraries/titles/' . $this->movie('Star Wars')['id'] . '/scan'),
            403,
            'forbidden',
        );

        foreach ([$this->movie('Dune')['id'], '999999', self::LONG_ID] as $id) {
            $this->assertProblem($this->asApp($token, 'POST', "libraries/titles/{$id}/scan"), 404, 'not_found');
        }

        $this->assertSame(0, $this->db->table('jobs')->countAllResults());

        foreach ([true, false] as $queued) {
            $response = $this->asApp($token, 'POST', "libraries/titles/{$road}/scan");
            $response->assertStatus(202);
            $this->assertSame(['queued' => $queued], $this->json($response));
        }

        $this->assertSame(['scan_library'], array_column($this->db->table('jobs')->get()->getResultArray(), 'type'));

        foreach (
            [
                ['GET', 'admin/review'],
                ['GET', 'admin/titles'],
                ['GET', "admin/titles/{$road}/match"],
                ['GET', "admin/titles/{$road}/search"],
                ['POST', "admin/titles/{$road}/match"],
                ['POST', "admin/titles/{$road}/merge"],
                ['POST', "admin/titles/{$road}/no-record"],
                ['POST', "admin/titles/{$road}/automatic"],
                ['PATCH', "admin/titles/{$road}"],
                ['POST', "admin/titles/{$road}/refresh"],
            ] as [$method, $path]
        ) {
            $this->assertProblem($this->asApp($token, $method, $path), 403, 'forbidden');
        }
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('devices');

        if ($this->edits !== null) {
            Services::injectMock('catalogCorrection', $this->edits);
        }
    }

    /** @return array{string, string|null} the text and the year TMDB was last asked for */
    private function asked(): array
    {
        $sent = $this->tmdb->api->sent[array_key_last($this->tmdb->api->sent)];
        parse_str((string) parse_url((string) $sent[CURLOPT_URL], PHP_URL_QUERY), $query);

        return [$query['query'], $query['year'] ?? $query['primary_release_year'] ?? null];
    }

    private function metadataJobs(): int
    {
        return $this->db->table('jobs')->where(['type' => FetchMetadataJob::TYPE, 'status' => 'queued'])->countAllResults();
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
