<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Identity\Tests\Support\SignedInApp;
use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * Libraries as an app manages them (LIB-11 to LIB-13), with the rules of the
 * web pages: owners manage their own, without being administrators.
 *
 * @internal
 */
final class LibraryApiTest extends SessionTestCase
{
    use SignedInApp;

    /** Every route that manages libraries; {id} is the library of anamaria. */
    private const ROUTES = [
        ['GET', 'libraries/manage', null],
        ['POST', 'libraries', ['name' => 'More', 'kind' => 'movies', 'root' => 'main', 'path' => 'bob/films']],
        ['GET', 'libraries/{id}', null],
        ['PATCH', 'libraries/{id}', ['name' => 'Renamed']],
        ['POST', 'libraries/{id}/scan', []],
        ['PUT', 'libraries/{id}/kind', ['kind' => 'shows']],
        ['PUT', 'libraries/{id}/sharing', ['everyone' => false, 'accounts' => []]],
        ['POST', 'libraries/{id}/purge-missing', null],
        ['DELETE', 'libraries/{id}', null],
        ['GET', 'libraries/browse', null],
        ['POST', 'libraries/{id}/folders', ['root' => 'main', 'path' => 'bob/films']],
        ['DELETE', 'libraries/{id}/folders/{folder}', ['delete_entries' => true]],
    ];

    private const KEYS = ['id', 'name', 'kind', 'enabled', 'scan_interval_minutes', 'owner', 'shared_with_everyone', 'group', 'can_manage'];

    private const LONG_ID = '99999999999999999999';

    public function testAnonymousAndViewDevicesAreRefused(): void
    {
        $television = $this->app($this->ana, 'webos');

        foreach ($this->routes() as [$method, $path, $body]) {
            $this->assertProblem($this->anonymous($method, 'api/v1/' . $path, $body), 401, 'unauthenticated');
            $this->assertProblem($this->asApp($television, $method, $path, $body), 403, 'forbidden');
        }

        $this->assertUnchanged();
    }

    public function testHiddenLibraryIs404AndAGrantedOneIsReadOnly(): void
    {
        $this->mediaFile('film.mp4');
        $this->restrictTo($this->bob);
        $token = $this->app($this->bob);
        $path  = 'libraries/' . $this->films->id;

        $this->assertProblem($this->asApp($token, 'GET', $path), 404, 'not_found');
        $this->assertSame([], $this->read200($token, 'libraries/manage')['data']);

        foreach ($this->writes() as [$method, $write, $body]) {
            $this->assertProblem($this->asApp($token, $method, $write, $body), 404, 'not_found');
        }

        // Sharing records who may be shown the library but widens nothing: only a grant does.
        service('librarySharing')->share($this->actorOf($this->ana), $this->films->id, true, [(int) $this->bob->id]);
        $this->freshServices();
        $this->assertProblem($this->asApp($token, 'GET', $path), 404, 'not_found');

        $this->restrictTo($this->bob, [['scope' => 'library', 'scope_id' => $this->films->id]]);
        $this->freshServices();

        $shared = $this->read200($token, $path);
        $this->assertSame([false, 'shared', 'anamaria'], [$shared['can_manage'], $shared['group'], $shared['owner']['username']]);

        foreach (['folders', 'shared_with', 'shareable_accounts'] as $key) {
            $this->assertArrayNotHasKey($key, $shared);
        }

        $this->assertSame([$this->films->id], array_column($this->read200($token, 'libraries/manage')['data'], 'id'));

        // Before the password is asked for, whatever the action.
        foreach ($this->writes() as [$method, $write, $body]) {
            $this->assertProblem($this->asApp($token, $method, $write, $body), 403, 'forbidden');
        }

        $this->assertUnchanged();
    }

    public function testListsTheLibrariesToManage(): void
    {
        $bobs  = $this->libraryOf($this->bob, 'bob', 'bob/films');
        $token = $this->app($this->admin);
        service('libraryAccess')->update($this->actorOf($this->admin), $bobs->id, $bobs->name, null, false);
        $this->freshServices();

        $list = $this->read200($token, 'libraries/manage');

        $this->assertSame(['data', 'meta', 'can_create'], array_keys($list));
        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 2], $list['meta']);
        $this->assertTrue($list['can_create']);
        $this->assertSame(self::KEYS, array_keys($list['data'][0]));
        $this->assertSame(
            [
                'id'                    => $this->films->id,
                'name'                  => 'Films of anamaria',
                'kind'                  => 'movies',
                'enabled'               => true,
                'scan_interval_minutes' => null,
                'owner'                 => ['id' => (int) $this->ana->id, 'username' => 'anamaria'],
                'shared_with_everyone'  => false,
                'group'                 => 'shared',
                'can_manage'            => true,
            ],
            $list['data'][0],
        );
        $this->assertFalse($list['data'][1]['enabled']);

        $second = $this->read200($token, 'libraries/manage?per_page=1&page=2');
        $this->assertSame(['page' => 2, 'per_page' => 1, 'total' => 2], $second['meta']);
        $this->assertSame([$bobs->id], array_column($second['data'], 'id'));

        service('libraries')->create('Server', $this->films->kind);
        $groups = array_column($this->read200($token, 'libraries/manage')['data'], 'group', 'name');
        $this->assertSame('server', $groups['Server']);

        // Ana sees her own library only through the grant that names it.
        $this->restrictTo($this->ana, [['scope' => 'library', 'scope_id' => $this->films->id]]);
        $this->freshServices();
        $own = $this->read200($this->app($this->ana), 'libraries/manage');
        $this->assertSame(['own'], array_column($own['data'], 'group'));
        $this->assertTrue($own['can_create']);
    }

    public function testShowsALibraryWithItsFiles(): void
    {
        $playable = $this->mediaFile('Alpha.mp4');
        $gone     = $this->mediaFile('beta.mp4');
        $this->db->table('media_files')->where('id', $gone)->update(['status' => 'missing', 'missing_since' => '2026-12-02 10:00:00+00']);
        $this->db->table('scan_runs')->insert([
            'library_id' => $this->films->id,
            'kind'       => 'incremental',
            'status'     => 'failed',
            'started_at' => '2026-12-01 10:20:30+00',
            'message'    => 'The disk went away.',
        ]);
        $folder = service('libraries')->folders($this->films->id)[0];
        $token  = $this->app($this->ana);
        $path   = 'libraries/' . $this->films->id;

        $library = $this->read200($token, $path);

        $this->assertSame(
            [...self::KEYS, 'counts', 'scanning', 'last_run', 'files', 'folders', 'shared_with', 'shareable_accounts'],
            array_keys($library),
        );
        $this->assertSame(['present' => 1, 'missing' => 1, 'error' => 0], $library['counts']);
        $this->assertFalse($library['scanning']);
        $this->assertSame(
            ['status' => 'failed', 'started_at' => '2026-12-01T10:20:30Z', 'message' => 'The disk went away.'],
            $library['last_run'],
        );
        $this->assertSame(['page' => 1, 'per_page' => 100, 'total' => 2], $library['files']['meta']);
        $this->assertSame(
            [
                ['id' => $playable, 'path' => 'Alpha.mp4', 'status' => 'present', 'playable' => true],
                ['id' => $gone, 'path' => 'beta.mp4', 'status' => 'missing', 'playable' => false],
            ],
            $library['files']['data'],
        );
        $this->assertSame([['id' => $folder->id, 'root' => 'main', 'path' => 'ana/films']], $library['folders']);
        $this->assertSame([], $library['shared_with']);
        $this->assertSame([['id' => (int) $this->bob->id, 'username' => 'bogdan']], $library['shareable_accounts']);

        $found = $this->read200($token, $path . '?q=ALPH&page=9')['files'];
        $this->assertSame(['page' => 1, 'per_page' => 100, 'total' => 1], $found['meta']);
        $this->assertSame([$playable], array_column($found['data'], 'id'));
        $this->assertSame(2, $this->read200($token, $path . '?q[]=x')['files']['meta']['total']);

        $this->restrictTo($this->bob, [['scope' => 'library', 'scope_id' => $this->films->id]]);
        $this->assertNull($this->read200($this->app($this->bob), $path)['last_run']['message']);
    }

    public function testOwnerManagesWithoutBeingAdministrator(): void
    {
        $token = $this->app($this->ana);
        $path  = 'libraries/' . $this->films->id;

        $patched = $this->asApp($token, 'PATCH', $path, ['scan_interval_minutes' => 60]);
        $patched->assertStatus(200);
        $this->assertSame(self::KEYS, array_keys($this->json($patched)));
        $this->assertSame([60, 'Films of anamaria'], [$this->json($patched)['scan_interval_minutes'], $this->json($patched)['name']]);

        $renamed = $this->json($this->asApp($token, 'PATCH', $path, ['name' => ' Cinema ']));
        $this->assertSame(['Cinema', 60, true], [$renamed['name'], $renamed['scan_interval_minutes'], $renamed['enabled']]);

        // The change is made, but the library is out of the member's sight at once, so there is nothing to show back.
        $this->asApp($token, 'PATCH', $path, ['enabled' => false, 'scan_interval_minutes' => null]);
        $this->seeInDatabase('libraries', ['id' => $this->films->id, 'name' => 'Cinema', 'enabled' => 0, 'scan_interval_minutes' => null]);
        // A disabled library is out of sight of a member (no grant reaches it); an administrator sees it.
        $this->assertProblem($this->asApp($token, 'POST', $path . '/scan', []), 404, 'not_found');
        $administrator = $this->app($this->admin);
        $this->assertProblem($this->asApp($administrator, 'POST', $path . '/scan', []), 409, 'disabled');
        $this->asApp($administrator, 'PATCH', $path, ['enabled' => true])->assertStatus(200);

        foreach ([true, false] as $queued) {
            $response = $this->asApp($token, 'POST', $path . '/scan', []);
            $response->assertStatus(202);
            $this->assertSame(['queued' => $queued], $this->json($response));
        }

        $this->assertSame(1, $this->scansQueued());
        $this->assertProblem($this->asApp($token, 'PUT', $path . '/kind', ['kind' => 'shows']), 409, 'scan_active');
        $this->db->table('jobs')->where('type', ScanLibraryJob::TYPE)->delete();

        foreach ([true, false] as $changed) {
            $response = $this->asApp($token, 'PUT', $path . '/kind', ['kind' => 'shows']);
            $response->assertStatus(200);
            $this->assertSame(['changed' => $changed], $this->json($response));
        }

        $this->assertSame('shows', service('libraries')->get($this->films->id)->kind->value);
    }

    public function testScanTakesTheFoldersEmptiedOnPurpose(): void
    {
        $token  = $this->app($this->ana);
        $path   = 'libraries/' . $this->films->id . '/scan';
        $folder = service('libraries')->folders($this->films->id)[0];

        foreach ([[(string) $folder->id], 'all', [$folder->id, null], ['a' => $folder->id]] as $bad) {
            $response = $this->asApp($token, 'POST', $path, ['accept_empty' => $bad]);
            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame(['accept_empty'], array_keys($this->json($response)['errors']));
        }

        $this->assertProblem($this->asApp($token, 'POST', $path, ['accept_empty' => [$folder->id + 99]]), 404, 'not_found');
        $this->assertSame(0, $this->scansQueued());

        $this->asApp($token, 'POST', $path, ['accept_empty' => [$folder->id]])->assertStatus(202);

        $job = $this->db->table('jobs')->where('type', ScanLibraryJob::TYPE)->get()->getRowArray();
        $this->assertSame([$folder->id], json_decode($job['payload'], true)['accept_empty']);
        $this->assertCount(1, $this->audited('library.empty_confirmed'));
    }

    public function testCreateNeedsAGrant(): void
    {
        // Creating needs a folder grant; seeing the new library, here as for any member, a grant of access.
        $this->restrictTo($this->bob, [['scope' => 'all']]);
        $token = $this->app($this->bob);
        $body  = ['name' => 'Cartoons', 'kind' => 'mixed', 'root' => 'main', 'path' => 'bob/films'];

        $this->assertFalse($this->read200($token, 'libraries/manage')['can_create']);
        $this->assertProblem($this->asApp($token, 'POST', 'libraries', $body), 403, 'not_granted');

        service('folderGrants')->grant($this->actorOf($this->admin), (int) $this->bob->id, 'main', 'bob');
        $this->freshServices();

        $response = $this->asApp($token, 'POST', 'libraries', $body);

        $response->assertStatus(201);
        $created = $this->json($response);
        $this->assertSame([...self::KEYS, 'scanning'], array_keys($created));
        $this->assertSame(
            ['Cartoons', 'mixed', 1440, 'own', true, true],
            [$created['name'], $created['kind'], $created['scan_interval_minutes'], $created['group'], $created['can_manage'], $created['scanning']],
        );
        $this->assertSame(1, $this->scansQueued());
        $audit = $this->audited('library.created');
        $this->assertCount(2, $audit);
        $this->assertSame((int) $this->bob->id, (int) $audit[1]['user_id']);

        mkdir($this->root . '/bob/series');
        $manual = $this->asApp($token, 'POST', 'libraries', ['name' => 'Series', 'path' => 'bob/series', 'scan_interval_minutes' => null] + $body);
        $manual->assertStatus(201);
        $this->assertNull($this->json($manual)['scan_interval_minutes']);
    }

    public function testSharingPurgeAndDeleteNeedThePassword(): void
    {
        $gone = $this->mediaFile('film.mp4');
        $this->db->table('media_files')->where('id', $gone)->update(['status' => 'missing', 'missing_since' => '2026-12-02 10:00:00+00']);
        $file  = $this->root . '/ana/films/film.mp4';
        $token = $this->app($this->ana);
        $path  = 'libraries/' . $this->films->id;
        $share = ['everyone' => false, 'accounts' => [(int) $this->bob->id]];

        foreach (
            [
                ['PUT', $path . '/sharing', $share],
                ['POST', $path . '/purge-missing', null],
                ['DELETE', $path, null],
            ] as [$method, $write, $body]
        ) {
            $this->assertProblem($this->asApp($token, $method, $write, $body), 403, 'password_confirmation_required');
        }

        $this->assertUnchanged();
        $this->confirm($token);

        $this->asApp($token, 'PUT', $path . '/sharing', $share)->assertStatus(204);
        $this->assertSame([(int) $this->bob->id], $this->read200($token, $path)['shared_with']);

        $purged = $this->asApp($token, 'POST', $path . '/purge-missing');
        $purged->assertStatus(200);
        $this->assertSame(['removed' => 1], $this->json($purged));
        $this->dontSeeInDatabase('media_files', ['id' => $gone]);

        $kept = $this->mediaFile('kept.mp4');
        $this->asApp($token, 'DELETE', $path)->assertStatus(204);

        $this->dontSeeInDatabase('libraries', ['id' => $this->films->id]);
        $this->dontSeeInDatabase('media_files', ['id' => $kept]);
        $this->assertFileExists($file);
        $this->assertFileExists($this->root . '/ana/films/kept.mp4');

        foreach (['library.shared', 'library.purged', 'library.deleted'] as $event) {
            $this->assertCount(1, $this->audited($event), $event);
        }
    }

    public function testAPartialSharingBodyUnsharesNothing(): void
    {
        service('librarySharing')->share($this->actorOf($this->ana), $this->films->id, true, [(int) $this->bob->id]);
        $this->freshServices();
        $token = $this->app($this->ana);
        $this->confirm($token);
        $path = 'libraries/' . $this->films->id . '/sharing';

        foreach (
            [
                [['accounts' => []], ['everyone']],
                [['everyone' => false], ['accounts']],
                [[], ['everyone', 'accounts']],
                [['everyone' => '0', 'accounts' => []], ['everyone']],
                [['everyone' => false, 'accounts' => [(string) $this->bob->id]], ['accounts']],
                [['everyone' => false, 'accounts' => ['x' => 1]], ['accounts']],
            ] as [$body, $fields]
        ) {
            $response = $this->asApp($token, 'PUT', $path, $body);
            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame($fields, array_keys($this->json($response)['errors']));
        }

        $this->assertProblem($this->asApp($token, 'PUT', $path, ['everyone' => false, 'accounts' => [999]]), 422, 'unknown_account');

        $this->seeInDatabase('libraries', ['id' => $this->films->id, 'shared_all' => 1]);
        $this->assertSame(1, $this->db->table('library_shares')->where('library_id', $this->films->id)->countAllResults());
    }

    public function testCookieRequestsNeedCsrf(): void
    {
        $this->watchAs($this->ana);

        $create = ['POST', 'libraries', ['name' => 'More', 'kind' => 'movies', 'root' => 'main', 'path' => 'bob/films']];

        foreach ([$create, ...$this->writes()] as [$method, $path, $body]) {
            $response = $this->api($method, 'api/v1/' . $path, $body, ['X-CSRF-TOKEN' => 'wrong']);
            $this->assertProblem($response, 403, 'csrf_invalid');
        }

        $this->assertUnchanged();
        $this->api('POST', 'api/v1/libraries/' . $this->films->id . '/scan', [])->assertStatus(202);
    }

    public function testAHugeIdIsNotFound(): void
    {
        $token = $this->app($this->admin);

        foreach ([self::LONG_ID, '999', '0'] as $id) {
            foreach ($this->routes($id) as [$method, $path, $body]) {
                if (str_contains($path, '/' . $id)) {
                    $this->assertProblem($this->asApp($token, $method, $path, $body), 404, 'not_found');
                }
            }
        }
    }

    public function testBadInput(): void
    {
        $token = $this->app($this->ana);
        $path  = 'libraries/' . $this->films->id;
        $valid = ['name' => 'More', 'kind' => 'movies', 'root' => 'main', 'path' => 'ana/series'];
        mkdir($this->root . '/ana/series');

        foreach (
            [
                [['name' => 'Films of anamaria'], 409, 'name_taken'],
                [['path' => 'ana/films'], 409, 'overlap'],
                [['name' => ''], 422, 'name'],
                [['kind' => 'x'], 422, 'kind'],
                [['scan_interval_minutes' => 1], 422, 'interval'],
                [['scan_interval_minutes' => '60'], 422, 'interval'],
                [['path' => ['x']], 422, 'folder'],
                [['path' => 'ana/nothing'], 422, 'folder'],
                [['path' => 'bob/films'], 403, 'not_granted'],
            ] as [$change, $status, $code]
        ) {
            $this->assertProblem($this->asApp($token, 'POST', 'libraries', $change + $valid), $status, $code);
        }

        foreach (
            [
                [['name' => 5], 'name'],
                [['scan_interval_minutes' => 1], 'interval'],
                [['scan_interval_minutes' => '60'], 'interval'],
                [['scan_interval_minutes' => 60.5], 'interval'],
            ] as [$body, $code]
        ) {
            $this->assertProblem($this->asApp($token, 'PATCH', $path, $body), 422, $code);
        }

        foreach (['0', 0, null] as $enabled) {
            $response = $this->asApp($token, 'PATCH', $path, ['enabled' => $enabled]);
            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame(['enabled'], array_keys($this->json($response)['errors']));
        }

        $this->assertProblem($this->asApp($token, 'PUT', $path . '/kind', ['kind' => 'x']), 422, 'kind');
        $this->assertUnchanged();
    }

    public function testResponsesMatchTheDescription(): void
    {
        $token    = $this->app($this->ana);
        $list     = $this->read200($token, 'libraries/manage');
        $library  = $this->read200($token, 'libraries/' . $this->films->id);
        $document = json_decode((string) file_get_contents(ROOTPATH . 'docs/openapi.yaml'), true, 512, JSON_THROW_ON_ERROR);
        $schemas  = $document['components']['schemas'];

        $this->assertSame(array_keys($schemas['ManagedLibrary']['properties']), array_keys($list['data'][0]));
        $this->assertSame(
            [...array_keys($schemas['ManagedLibrary']['properties']), ...array_keys($schemas['LibraryDetails']['allOf'][1]['properties'])],
            array_keys($library),
        );
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('devices');
    }

    /**
     * @param string|null $id of the library in the addresses; the one of anamaria when null
     *
     * @return list<array{string, string, array<string, mixed>|null}>
     */
    private function routes(?string $id = null): array
    {
        $id ??= (string) $this->films->id;
        $folder = (string) service('libraries')->folders($this->films->id)[0]->id;

        return array_map(
            static fn (array $route): array => [$route[0], str_replace(['{id}', '{folder}'], [$id, $folder], $route[1]), $route[2]],
            self::ROUTES,
        );
    }

    /** @return list<array{string, string, array<string, mixed>|null}> the routes that change one library */
    private function writes(): array
    {
        return array_values(array_filter(
            $this->routes(),
            static fn (array $route): bool => $route[0] !== 'GET' && $route[1] !== 'libraries',
        ));
    }

    /** The library of anamaria is as it was set up. */
    private function assertUnchanged(): void
    {
        $this->seeInDatabase('libraries', ['id' => $this->films->id, 'name' => 'Films of anamaria', 'kind' => 'movies', 'enabled' => 1]);
        $this->assertSame(['ana/films'], array_column(service('libraries')->folders($this->films->id), 'relativePath'));
        $this->assertSame(1, $this->db->table('libraries')->countAllResults());
        $this->assertSame(0, $this->scansQueued());
        $this->assertSame([], $this->audited('library.deleted'));
        $this->assertSame([], $this->audited('library.purged'));
    }

    private function scansQueued(): int
    {
        return $this->db->table('jobs')->where('type', ScanLibraryJob::TYPE)->countAllResults();
    }

    /** @return list<array<string, mixed>> */
    private function audited(string $event): array
    {
        return $this->db->table('audit_events')->where('event', $event)->orderBy('id')->get()->getResultArray();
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
