<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Identity\Tests\Support\SignedInApp;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * The folder picker, the folders of a library and folder access as an app uses
 * them (LIB-12). anamaria was given main:ana, bogdan nothing.
 *
 * @internal
 */
final class FolderApiTest extends SessionTestCase
{
    use SignedInApp;

    private const LONG_ID = '99999999999999999999';

    public function testAMemberSeesOnlyGrantedFolders(): void
    {
        mkdir($this->root . '/ana/films/.hidden');
        // A link in a granted folder that leads out of it is neither offered nor opened.
        symlink($this->root . '/bob', $this->root . '/ana/escape');
        symlink($this->root . '/nowhere', $this->root . '/ana/dangling');
        symlink($this->root . '/ana/films', $this->root . '/ana/shortcut');
        $token = $this->app($this->ana);

        $picker = $this->read200($token, 'libraries/browse');

        $this->assertSame(
            [
                'has_media_roots' => true,
                'starts'          => [['root' => 'main', 'path' => 'ana']],
                'folder'          => ['root' => 'main', 'path' => 'ana', 'parent' => null, 'children' => ['ana/films', 'ana/shortcut']],
            ],
            $picker,
        );
        $this->assertSame(
            ['root' => 'main', 'path' => 'ana/films', 'parent' => 'ana', 'children' => []],
            $this->read200($token, 'libraries/browse?root=main&path=ana/films')['folder'],
        );

        $details = [];

        foreach (
            [
                ['main', 'bob/films'],
                ['main', 'bob/nothing'],
                ['main', '..'],
                ['main', '../secret.txt'],
                ['main', 'ana/../bob'],
                ['main', 'ana/../nothing'],
                ['main', '/etc'],
                ['main', 'nowhere'],
                ['main', 'ana/escape'],
                ['main', 'ana/escape/films'],
                // Whether something exists behind a link that leaves the grant is not said.
                ['main', 'ana/escape/nothing'],
                ['main', 'ana/escape/films/nothing'],
                ['main', 'ana/./escape/nothing'],
                ['main', 'ana/dangling'],
                ['main', 'ana/dangling/nothing'],
                ['main', ''],
                ['other', 'ana'],
            ] as [$root, $path]
        ) {
            // Encoded, so that the dots arrive as they were sent.
            $response = $this->asApp($token, 'GET', 'libraries/browse?' . http_build_query(['root' => $root, 'path' => $path]));
            $this->assertProblem($response, 403, 'not_granted');
            $details[] = $this->json($response)['detail'];
        }

        // Inside the grant a folder that is not there is said to be so.
        foreach (['ana/nothing', 'ana/films/nothing', 'ana/shortcut/nothing', "ana/\0x"] as $path) {
            $query = http_build_query(['root' => 'main', 'path' => $path]);
            $this->assertProblem($this->asApp($token, 'GET', 'libraries/browse?' . $query), 422, 'folder');
        }

        $encoded = http_build_query(['root' => 'main', 'path' => 'ana/films']);
        $this->assertSame('ana/films', $this->read200($token, 'libraries/browse?' . $encoded)['folder']['path']);
        $this->assertCount(1, array_unique($details));
        $this->assertSame($picker, $this->read200($token, 'libraries/browse?root[]=x&path[]=y'));
        $this->assertSame($picker, $this->read200($token, 'libraries/browse?path=bob'));

        // With two places to start, none is opened for the app.
        service('libraryAccess')->grant($this->actorOf($this->admin), (int) $this->ana->id, 'main', 'bob');
        $this->freshServices();
        $two = $this->read200($token, 'libraries/browse');
        $this->assertSame(['ana', 'bob'], array_column($two['starts'], 'path'));
        $this->assertNull($two['folder']);
    }

    public function testAnAdministratorOnAMembersLibraryIsBoundByTheOwner(): void
    {
        $token = $this->app($this->admin);
        $query = 'libraries/browse?library_id=' . $this->films->id;

        $this->assertSame([['root' => 'main', 'path' => 'ana']], $this->read200($token, $query)['starts']);
        $this->assertProblem($this->asApp($token, 'GET', $query . '&root=main&path=bob/films'), 403, 'not_granted');
        $this->assertProblem(
            $this->asApp($token, 'POST', 'libraries/' . $this->films->id . '/folders', ['root' => 'main', 'path' => 'bob/films']),
            403,
            'not_granted',
        );
        $this->assertCount(1, service('libraries')->folders($this->films->id));

        // For the grant picker the administrator sees everything.
        $all = $this->read200($token, 'libraries/browse');
        $this->assertSame([['root' => 'main', 'path' => '']], $all['starts']);
        $this->assertSame(['ana', 'bob'], $all['folder']['children']);
        $this->assertSame($all, $this->read200($token, 'libraries/browse?library_id[]=1'));
        $this->assertProblem($this->asApp($token, 'GET', 'libraries/browse?root=main&path=..'), 422, 'folder');
    }

    public function testAFolderNameThatIsNotTextIsRefused(): void
    {
        mkdir($this->root . "/ana/\xFF");
        $token = $this->app($this->ana);

        $this->assertSame(['ana/films'], $this->read200($token, 'libraries/browse')['folder']['children']);
        $this->assertProblem($this->asApp($token, 'GET', 'libraries/browse?root=main&path=ana/%FF'), 422, 'folder');
    }

    public function testTheOnlyStartThatCannotBeOpenedIsStillAnswered(): void
    {
        rmdir($this->root . '/ana/films');
        rmdir($this->root . '/ana');

        $this->assertSame(
            ['has_media_roots' => true, 'starts' => [['root' => 'main', 'path' => 'ana']], 'folder' => null],
            $this->read200($this->app($this->ana), 'libraries/browse'),
        );
    }

    public function testAStoredGrantThatIsNotTextDoesNotBreakTheLists(): void
    {
        $this->db->table('account_folders')->insert(['user_id' => (int) $this->ana->id, 'root_key' => 'main', 'relative_path' => "bad\xFF"]);

        $picker = $this->read200($this->app($this->ana), 'libraries/browse');
        $this->assertSame([['root' => 'main', 'path' => 'ana']], $picker['starts']);
        $this->assertSame('ana', $picker['folder']['path']);

        // The administrator still sees it, and so can take it away.
        $token  = $this->app($this->admin);
        $grants = $this->read200($token, 'admin/folders')['grants'];
        $this->assertSame(['ana', 'bad?'], array_column($grants, 'path'));

        $this->confirm($token);
        $revoked = $this->asApp($token, 'DELETE', 'admin/folders/' . $grants[1]['id']);

        $revoked->assertStatus(200);
        $this->assertSame(['ana'], array_column($this->read200($token, 'admin/folders')['grants'], 'path'));
        $this->assertSame('main:bad?', json_decode($this->audited('folder.revoked')[0]['context'], true)['folder']);
    }

    public function testAPathTooLongForTheDiskIsRefusedUnread(): void
    {
        $token  = $this->app($this->ana);
        $folder = 'libraries/' . $this->films->id . '/folders';
        // Every part of a path is looked up, so a long one would hold the server up.
        $long = ['ana' . str_repeat('/a', 3000), 'ana' . str_repeat('/', 4094), 'bob' . str_repeat('/a', 3000)];

        foreach ($long as $path) {
            $this->assertProblem($this->asApp($token, 'POST', $folder, ['root' => 'main', 'path' => $path]), 422, 'folder');
        }

        $query = http_build_query(['root' => 'main', 'path' => $long[1]]);
        $this->assertProblem($this->asApp($token, 'GET', 'libraries/browse?' . $query), 422, 'folder');

        // 4096 bytes are still read.
        $query = http_build_query(['root' => 'main', 'path' => 'ana' . str_repeat('/', 4093)]);
        $this->assertSame('ana', $this->read200($token, 'libraries/browse?' . $query)['folder']['path']);

        $administrator = $this->app($this->admin);
        $this->confirm($administrator);
        $body = ['account_id' => (int) $this->bob->id, 'root' => 'main', 'path' => 'bob' . str_repeat('/', 4094)];
        $this->assertProblem($this->asApp($administrator, 'POST', 'admin/folders', $body), 422, 'folder');
    }

    public function testWithoutAGrantThereIsNoPicker(): void
    {
        $token = $this->app($this->bob);

        $this->assertProblem($this->asApp($token, 'GET', 'libraries/browse'), 403, 'not_granted');
        $this->assertProblem($this->asApp($token, 'GET', 'libraries/browse?root=main&path=bob'), 403, 'not_granted');
    }

    public function testAnotherAccountsLibraryIs404(): void
    {
        // Nothing reaches a library without a grant.
        $this->restrictTo($this->bob);
        $token  = $this->app($this->bob);
        $path   = 'libraries/' . $this->films->id . '/folders';
        $folder = service('libraries')->folders($this->films->id)[0];
        $writes = [
            ['POST', $path, ['root' => 'main', 'path' => 'bob/films']],
            ['DELETE', $path . '/' . $folder->id, ['delete_entries' => true]],
        ];

        foreach ([(string) $this->films->id, '999', '0', 'abc', $this->films->id . 'x', self::LONG_ID] as $id) {
            $this->assertProblem($this->asApp($token, 'GET', 'libraries/browse?library_id=' . $id), 404, 'not_found');
        }

        foreach ($writes as [$method, $write, $body]) {
            $this->assertProblem($this->asApp($token, $method, $write, $body), 404, 'not_found');
        }

        // Granted to someone, it is still not theirs to change.
        $this->restrictTo($this->bob, [['scope' => 'library', 'scope_id' => $this->films->id]]);
        $this->freshServices();
        $this->assertProblem($this->asApp($token, 'GET', 'libraries/browse?library_id=' . $this->films->id), 403, 'forbidden');

        foreach ($writes as [$method, $write, $body]) {
            $this->assertProblem($this->asApp($token, $method, $write, $body), 403, 'forbidden');
        }

        $this->assertCount(1, service('libraries')->folders($this->films->id));
    }

    public function testAddsAndRemovesFolders(): void
    {
        $file  = $this->mediaFile('film.mp4');
        $films = service('libraries')->folders($this->films->id)[0];
        mkdir($this->root . '/ana/series');
        $token = $this->app($this->ana);
        $path  = 'libraries/' . $this->films->id . '/folders';

        // Without a path nothing is added: an empty one would be the whole root.
        foreach ([[], ['root' => 'main'], ['root' => 'main', 'path' => null], ['root' => 'main', 'path' => ['x']]] as $body) {
            $this->assertProblem($this->asApp($token, 'POST', $path, $body), 422, 'folder');
        }

        $added = $this->asApp($token, 'POST', $path, ['root' => 'main', 'path' => 'ana/series']);
        $added->assertStatus(201);
        $series = $this->json($added);
        $this->assertSame(['id', 'root', 'path'], array_keys($series));
        $this->assertSame(['main', 'ana/series'], [$series['root'], $series['path']]);
        $this->assertProblem($this->asApp($token, 'POST', $path, ['root' => 'main', 'path' => 'ana/series']), 409, 'overlap');
        $this->assertCount(1, $this->audited('library.folder_added'));

        // A folder without entries goes without the password.
        $this->asApp($token, 'DELETE', $path . '/' . $series['id'])->assertStatus(204);

        foreach ([(string) $series['id'], self::LONG_ID, '0'] as $gone) {
            $this->assertProblem($this->asApp($token, 'DELETE', $path . '/' . $gone), 404, 'not_found');
        }

        $remove = $path . '/' . $films->id;

        foreach ([null, ['delete_entries' => false], ['delete_entries' => '1'], ['delete_entries' => 1], ['delete_entries' => 'true']] as $body) {
            $this->assertProblem($this->asApp($token, 'DELETE', $remove, $body), 409, 'folder_has_entries');
        }

        $this->assertProblem($this->asApp($token, 'DELETE', $remove, ['delete_entries' => true]), 403, 'password_confirmation_required');
        $this->seeInDatabase('media_files', ['id' => $file]);

        $this->confirm($token);
        $this->asApp($token, 'DELETE', $remove, ['delete_entries' => true])->assertStatus(204);

        $this->dontSeeInDatabase('media_files', ['id' => $file]);
        $this->assertSame([], service('libraries')->folders($this->films->id));
        $this->assertFileExists($this->root . '/ana/films/film.mp4');
        $this->assertCount(2, $this->audited('library.folder_removed'));
    }

    public function testAFolderOfAnotherLibraryIsNotRemovedThroughThisOne(): void
    {
        $bobs   = $this->libraryOf($this->bob, 'bob', 'bob/films');
        $folder = service('libraries')->folders($bobs->id)[0];
        $token  = $this->app($this->ana);

        $this->assertProblem(
            $this->asApp($token, 'DELETE', 'libraries/' . $this->films->id . '/folders/' . $folder->id),
            404,
            'not_found',
        );
        $this->assertCount(1, service('libraries')->folders($bobs->id));
    }

    public function testGivesAndTakesAwayFolders(): void
    {
        $member = $this->app($this->ana);
        $this->assertProblem($this->asApp($member, 'GET', 'admin/folders'), 403, 'forbidden');
        $this->assertProblem($this->asApp($member, 'POST', 'admin/folders', []), 403, 'forbidden');

        $token = $this->app($this->admin);
        $list  = $this->read200($token, 'admin/folders');

        $this->assertSame(['grants', 'accounts'], array_keys($list));
        $this->assertSame(['id', 'account_id', 'username', 'root', 'path'], array_keys($list['grants'][0]));
        $grant = $list['grants'][0];
        $this->assertSame(
            [(int) $this->ana->id, 'anamaria', 'main', 'ana'],
            [$grant['account_id'], $grant['username'], $grant['root'], $grant['path']],
        );
        $this->assertSame(
            [['id' => (int) $this->ana->id, 'username' => 'anamaria'], ['id' => (int) $this->bob->id, 'username' => 'bogdan']],
            $list['accounts'],
        );

        $body = ['account_id' => (int) $this->bob->id, 'root' => 'main', 'path' => 'bob'];
        $this->assertProblem($this->asApp($token, 'POST', 'admin/folders', $body), 403, 'password_confirmation_required');
        $this->assertProblem($this->asApp($token, 'DELETE', 'admin/folders/' . $grant['id']), 403, 'password_confirmation_required');
        $this->assertSame(1, $this->db->table('account_folders')->countAllResults());

        $this->confirm($token);

        foreach ([999, (string) $this->bob->id, null] as $account) {
            $this->assertProblem($this->asApp($token, 'POST', 'admin/folders', ['account_id' => $account] + $body), 422, 'unknown_account');
        }

        // Without a path nothing is given: an empty one would be the whole root.
        foreach ([['account_id' => (int) $this->bob->id, 'root' => 'main'], ['path' => null] + $body] as $bad) {
            $this->assertProblem($this->asApp($token, 'POST', 'admin/folders', $bad), 422, 'folder');
        }

        $this->assertProblem($this->asApp($token, 'POST', 'admin/folders', ['path' => '..'] + $body), 422, 'folder');
        $this->asApp($token, 'POST', 'admin/folders', $body)->assertStatus(204);
        $this->assertProblem($this->asApp($token, 'POST', 'admin/folders', $body), 409, 'grant_exists');

        foreach (['999', self::LONG_ID] as $id) {
            $this->assertProblem($this->asApp($token, 'DELETE', 'admin/folders/' . $id), 404, 'not_found');
        }

        $revoked = $this->asApp($token, 'DELETE', 'admin/folders/' . $grant['id']);
        $revoked->assertStatus(200);
        $this->assertSame(['disabled_libraries' => 1], $this->json($revoked));
        $this->seeInDatabase('libraries', ['id' => $this->films->id, 'enabled' => 0]);
        $this->assertSame(
            [(int) $this->bob->id],
            array_column($this->read200($token, 'admin/folders')['grants'], 'account_id'),
        );
        $this->assertCount(2, $this->audited('folder.granted'));
        $this->assertCount(1, $this->audited('folder.revoked'));
    }

    public function testViewDevicesCannotBrowse(): void
    {
        $television = $this->app($this->admin, 'webos');
        $path       = 'libraries/' . $this->films->id . '/folders';

        foreach (
            [
                ['GET', 'libraries/browse'],
                ['POST', $path],
                ['DELETE', $path . '/1'],
                ['GET', 'admin/folders'],
                ['POST', 'admin/folders'],
                ['DELETE', 'admin/folders/1'],
            ] as [$method, $route]
        ) {
            $this->assertProblem($this->asApp($television, $method, $route), 403, 'forbidden');
        }
    }

    public function testCookieRequestsNeedCsrf(): void
    {
        $this->watchAs($this->admin);

        foreach (
            [
                ['POST', 'admin/folders', ['account_id' => (int) $this->bob->id, 'root' => 'main', 'path' => 'bob']],
                ['DELETE', 'admin/folders/1', null],
            ] as [$method, $path, $body]
        ) {
            $response = $this->api($method, 'api/v1/' . $path, $body, ['X-CSRF-TOKEN' => 'wrong']);
            $this->assertProblem($response, 403, 'csrf_invalid');
        }

        $this->assertSame(1, $this->db->table('account_folders')->countAllResults());
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('devices');
    }

    /** @return list<array<string, mixed>> */
    private function audited(string $event): array
    {
        return $this->db->table('audit_events')->where('event', $event)->get()->getResultArray();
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
