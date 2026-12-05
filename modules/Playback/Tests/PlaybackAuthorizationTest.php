<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\TestResponse;
use Modules\Identity\Services\Proof;
use Modules\Library\Services\Library;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * The required tests of docs/SECURITY.md as far as playback is concerned:
 * anonymous access, CSRF, profile isolation, PIN, libraries, grant expiry,
 * revocation and cross-file misuse, traversal and symlink escape.
 *
 * @internal
 */
final class PlaybackAuthorizationTest extends SessionTestCase
{
    public function testAnonymousCallersGetNothing(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $id            = $this->started($file)['id'];
        $this->session = [];

        $this->assertProblem($this->play($file), 401, 'unauthenticated');
        $this->assertProblem($this->api('GET', "api/v1/playback/{$id}"), 401, 'unauthenticated');
        $this->assertProblem($this->api('POST', "api/v1/playback/{$id}/seek", ['position_ms' => 1]), 401, 'unauthenticated');
        $this->assertProblem($this->api('DELETE', "api/v1/playback/{$id}"), 401, 'unauthenticated');
        $this->assertSame(1, $this->db->table('playback_sessions')->where('revoked_at', null)->countAllResults());
    }

    public function testAProfileMustBeSelected(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->actingAs($this->ana);

        $this->assertProblem($this->play($file), 403, 'profile_required');
        $this->assertSame(0, $this->db->table('playback_sessions')->countAllResults());
    }

    public function testALockedPinProfileCannotUseTheApi(): void
    {
        $file                                = $this->mediaFile('a.mp4');
        $kid                                 = $this->createProfile($this->ana, 'Private', '4821');
        $this->profiles[(int) $this->ana->id] = $kid;
        $this->actingAs($this->ana);

        $this->assertProblem($this->api('POST', "api/v1/profiles/{$kid->id}/select", ['pin' => '0000']), 403, 'invalid_pin');
        $this->assertProblem($this->play($file), 403, 'profile_required');

        $this->api('POST', "api/v1/profiles/{$kid->id}/select", ['pin' => '4821'])->assertStatus(200);
        $session = $this->started($file);
        $this->travel(31 * 60);

        $this->assertProblem($this->api('GET', 'api/v1/playback/' . $session['id']), 403, 'profile_required');
        // The grant itself goes on: a television plays longer than the PIN stays entered.
        $this->assertServed($session['url']);
    }

    public function testUnsafeRequestsNeedTheCsrfToken(): void
    {
        $file = $this->mediaFile('a.mkv');
        $this->watchAs($this->ana);
        $id = $this->started($file)['id'];

        foreach ([['POST', 'api/v1/playback'], ['POST', "api/v1/playback/{$id}/seek"], ['DELETE', "api/v1/playback/{$id}"]] as [$method, $path]) {
            $this->assertProblem($this->forged($method, $path, ['media_file_id' => $file, 'position_ms' => 1]), 403, 'csrf_invalid');
        }

        $row = $this->sessionRow($id);
        $this->assertNull($row['revoked_at']);
        $this->assertSame(1, (int) $row['generation']);
        $this->assertSame(1, $this->db->table('playback_sessions')->countAllResults());
    }

    public function testSessionsBelongToOneProfile(): void
    {
        $file = $this->mediaFile('a.mkv');
        $this->share($this->films, true);
        $other = $this->createProfile($this->ana, 'Second');
        $this->watchAs($this->ana);
        $session = $this->started($file);

        $this->api('POST', "api/v1/profiles/{$other->id}/select", [])->assertStatus(200);
        $this->assertHidden($session['id']);

        // Not even an administrator, through these endpoints.
        foreach ([$this->bob, $this->admin] as $account) {
            $this->watchAs($account);
            $this->assertHidden($session['id']);
        }

        $this->assertNull($this->sessionRow($session['id'])['revoked_at']);
        $this->assertSame(1, (int) $this->sessionRow($session['id'])['generation']);
    }

    public function testOnlyFilesOfVisibleLibrariesCanBePlayed(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->bob);
        $this->assertProblem($this->play($file), 404, 'not_found');

        $this->share($this->films, false, [(int) $this->bob->id]);
        $this->assertServed($this->started($file)['url']);

        $this->watchAs($this->admin);
        $this->assertServed($this->started($file)['url']);
    }

    public function testUnsharingEndsTheGrantForGood(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->share($this->films, false, [(int) $this->bob->id]);
        $this->watchAs($this->bob);
        $session = $this->started($file);
        $this->watchAs($this->ana);
        $own = $this->started($file);

        $this->share($this->films, false);

        $this->assertRefused($session['url']);
        $this->assertNotNull($this->sessionRow($session['id'])['revoked_at']);
        $this->assertSame(1, $this->db->table('audit_events')->where('event', 'playback.revoked')->countAllResults());
        $this->assertServed($own['url']);

        $this->share($this->films, false, [(int) $this->bob->id]);
        $this->assertRefused($session['url']);
        $this->watchAs($this->bob);
        $this->assertProblem($this->api('GET', 'api/v1/playback/' . $session['id']), 404, 'not_found');
        $this->assertServed($this->started($file)['url']);
    }

    public function testADisabledLibraryPlaysForNobody(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $session = $this->started($file);

        service('libraryAccess')->update($this->actorOf($this->ana), $this->films->id, $this->films->name, null, false);

        $this->assertRefused($session['url']);
        $this->assertProblem($this->play($file), 404, 'not_found');
        $this->watchAs($this->admin);
        $this->assertProblem($this->play($file), 404, 'not_found');
    }

    public function testTakingTheFolderAwayEndsPlayback(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $session = $this->started($file);
        $access  = service('libraryAccess');
        $admin   = $this->actorOf($this->admin);

        $access->revoke($admin, $access->allGrants($admin)[0]->id);

        $this->assertRefused($session['url']);
        $this->assertProblem($this->play($file), 404, 'not_found');

        // Also when something enables the library again without the folder (command line).
        service('libraries')->update($this->films->id, $this->films->name, null, true);
        $this->assertProblem($this->play($file), 404, 'not_found');
    }

    public function testAFolderTurnedIntoALinkOutOfTheGrantIsRefused(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->media->file('root/bob/films/a.mp4', 'a file of someone else');
        $this->watchAs($this->ana);
        $session = $this->started($file);

        rename($this->root . '/ana/films', $this->root . '/ana/old');
        symlink($this->root . '/bob/films', $this->root . '/ana/films');

        $this->assertRefused($session['url']);
        $this->assertProblem($this->play($file), 404, 'not_found');
    }

    public function testAFileSwappedForALinkOutOfTheRootIsRefused(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $session = $this->started($file);

        unlink($this->root . '/ana/films/a.mp4');
        symlink($this->media->path . '/secret.txt', $this->root . '/ana/films/a.mp4');

        $this->assertRefused($session['url']);
        $this->assertProblem($this->play($file), 422, 'file_missing');
    }

    public function testAStoredPathCannotTraverseOutOfTheRoot(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->db->table('media_files')->where('id', $file)->update(['relative_path' => '../../../secret.txt']);
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file), 422, 'file_missing');
    }

    public function testAGrantFollowsNeitherAMovedFileNorWhatTookItsPlace(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $session = $this->started($file);

        rename($this->root . '/ana/films/a.mp4', $this->root . '/ana/films/renamed.mp4');
        $this->media->file('root/ana/films/a.mp4', 'another film');
        $this->db->table('media_files')->where('id', $file)->update(['relative_path' => 'renamed.mp4']);

        $this->assertRefused($session['url']);
    }

    public function testAMissingFileIsRefusedUntilItReturns(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $session = $this->started($file);

        $this->db->table('media_files')->where('id', $file)->update(['status' => 'missing', 'missing_since' => '2026-12-02 10:00:00+00']);
        $this->assertRefused($session['url']);
        // The session stays its owner's to read.
        $this->api('GET', 'api/v1/playback/' . $session['id'])->assertStatus(200);

        // An unmounted disk is not a lost permission.
        $this->db->table('media_files')->where('id', $file)->update(['status' => 'present', 'missing_since' => null]);
        rename($this->root, $this->root . '.away');
        $this->assertRefused($session['url']);
        rename($this->root . '.away', $this->root);

        $this->assertServed($session['url']);
    }

    public function testDeletingTheCatalogEntryOrTheProfileEndsTheSession(): void
    {
        $file  = $this->mediaFile('a.mp4');
        $other = $this->createProfile($this->ana, 'Second');
        $this->actingAs($this->ana);
        $this->api('POST', "api/v1/profiles/{$other->id}/select", [])->assertStatus(200);
        $ofProfile = $this->started($file);
        $this->watchAs($this->ana);
        $ofFile = $this->started($file);

        service('profiles')->delete($this->ana, $other->id, new Proof('', self::PASSWORD, '127.0.0.1'));
        $this->assertRefused($ofProfile['url']);
        $this->assertServed($ofFile['url']);

        $this->db->table('media_files')->where('id', $file)->delete();
        $this->assertRefused($ofFile['url']);
        $this->assertSame(0, $this->db->table('playback_sessions')->countAllResults());
    }

    public function testGrantsExpire(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $idle = $this->started($file);

        $this->travel(4 * 3600);

        $this->assertRefused($idle['url']);

        $this->watchAs($this->ana);
        $long = $this->started($file);

        for ($hours = 3; $hours < 24; $hours += 3) {
            $this->travel(3 * 3600);
            $this->assertServed($long['url']);
        }

        $this->travel(3 * 3600);
        $this->assertRefused($long['url']);
    }

    public function testSigningOutRevokesTheAccountsGrants(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->share($this->films, true);
        $this->watchAs($this->bob);
        $others = $this->started($file);
        $this->watchAs($this->ana);
        $session = $this->started($file);

        $this->api('POST', 'api/v1/auth/logout')->assertStatus(204);

        $this->assertNotNull($this->sessionRow($session['id'])['revoked_at']);
        $this->assertRefused($session['url']);
        $this->assertServed($others['url']);
    }

    public function testChangingThePasswordEndsEarlierGrants(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mp4'));

        $account           = auth()->getProvider()->findById($this->ana->id);
        $account->password = 'another-Harbor-93';
        auth()->getProvider()->save($account);

        $this->assertRefused($session['url']);
        $this->assertNotNull($this->sessionRow($session['id'])['revoked_at']);
    }

    public function testChangingThePinEndsEarlierGrants(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mp4'));

        service('profiles')->update($this->ana, $this->profiles[(int) $this->ana->id]->id, ['pin' => '7390'], new Proof('', self::PASSWORD, '127.0.0.1'));

        $this->assertRefused($session['url']);
    }

    public function testABannedAccountLosesItsGrants(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mp4'));

        auth()->getProvider()->findById($this->ana->id)->ban();

        $this->assertRefused($session['url']);
    }

    public function testAGrantServesItsOwnFileAndSubtitlesOnly(): void
    {
        $a        = $this->mediaFile('a.mp4');
        $b        = $this->mediaFile('b.mp4');
        $ofA      = $this->subtitle($a, ['relative_path' => 'a.en.srt']);
        $ofB      = $this->subtitle($b, ['relative_path' => 'b.en.srt']);
        $private  = $this->libraryOf($this->bob, 'bob', 'bob/films');
        $ofOthers = $this->subtitle($this->mediaFile('c.mp4', library: $private), ['relative_path' => 'c.en.srt']);
        $this->watchAs($this->ana);
        $session = $this->started($a);
        $base    = substr($session['url'], 0, -strlen('/file'));

        $this->assertServed($session['url'])->assertHeader('X-Accel-Redirect', '/_media/main/ana/films/a.mp4');
        $this->assertSame(["{$base}/subtitles/{$ofA}.vtt"], array_column($session['subtitles'], 'url'));

        foreach ([$ofB, $ofOthers, 999_999] as $foreign) {
            $this->assertRefused("{$base}/subtitles/{$foreign}.vtt");
        }

        foreach (["0{$ofA}.vtt", "{$ofA}.srt", 'a.vtt'] as $name) {
            $this->assertRefused("{$base}/subtitles/{$name}");
        }

        $this->assertRefused("{$base}/hls/index.m3u8");
        $this->assertRefused('/stream/pmsg_' . str_repeat('A', 43) . "/subtitles/{$ofA}.vtt");
        $this->assertSame(0, $this->db->table('jobs')->like('type', 'convert_subtitle')->countAllResults());
    }

    /** @param list<int> $accounts */
    private function share(Library $library, bool $everyone, array $accounts = []): void
    {
        service('libraryAccess')->share($this->actorOf($this->ana), $library->id, $everyone, $accounts);
    }

    private function assertHidden(string $id): void
    {
        $this->assertProblem($this->api('GET', "api/v1/playback/{$id}"), 404, 'not_found');
        $this->assertProblem($this->api('POST', "api/v1/playback/{$id}/seek", ['position_ms' => 1]), 404, 'not_found');
        $this->assertProblem($this->api('DELETE', "api/v1/playback/{$id}"), 404, 'not_found');
    }

    /**
     * A request another site could make the browser send: cookies, but no token.
     *
     * @param array<string, mixed> $body
     */
    private function forged(string $method, string $path, array $body): TestResponse
    {
        $this->headers     = ['Content-Type' => 'application/json'];
        $this->requestBody = json_encode($body, JSON_THROW_ON_ERROR);

        return $this->send($method, $path);
    }
}
