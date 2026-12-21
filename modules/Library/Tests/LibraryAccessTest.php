<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Pms;
use Config\Services;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Tests\Support\IdentityTestCase;
use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Library\Services\Library;
use Modules\Library\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Per-account libraries through their pages (LIB-11 to LIB-13): who sees what,
 * who may change it, and which folders an account can reach.
 *
 * @internal
 */
final class LibraryAccessTest extends IdentityTestCase
{
    private TemporaryDirectory $media;
    private string $root;
    private User $admin;
    private User $ana;
    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->media = new TemporaryDirectory();
        $this->root  = $this->media->path . '/root';

        foreach (['ana/films', 'ana/series', 'bob', 'secret/private'] as $folder) {
            mkdir($this->root . '/' . $folder, recursive: true);
        }

        $this->media->file('root/ana/films/Movie (2001).mkv', 'original');
        mkdir($this->media->path . '/cache');
        config(Pms::class)->mediaRoots = 'main:' . $this->root;
        // The administration menu, which the folder pages carry, looks at the cache's disk.
        config(Pms::class)->cachePath = $this->media->path . '/cache';
        $this->freshServices();

        $this->admin = $this->createAccount('keeper', AccountService::ROLE_ADMIN);
        $this->ana   = $this->createAccount('anamaria');
        $this->bob   = $this->createAccount('bogdan');
    }

    protected function tearDown(): void
    {
        $this->media->remove();

        parent::tearDown();
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['libraries', 'libraryAccess', 'folderAccess', 'folderGrants', 'librarySharing', 'jobQueue', 'accounts', 'auditLog'] as $name) {
            Services::resetSingle($name);
        }
    }

    public function testAnAccountWithoutFoldersCannotCreateALibrary(): void
    {
        $this->signIn($this->ana);

        $this->visit('/libraries')->assertSee(lang('Library.web.noFolders'));
        $this->visit('/libraries/new')->assertStatus(403);
        $this->submit('/libraries', $this->newLibrary('ana/films'));

        $this->assertSame(0, $this->db->table('libraries')->countAllResults());
    }

    public function testOnlyAnAdministratorGivesFoldersAndOnlyWithThePassword(): void
    {
        $this->signIn($this->ana);
        $this->visit('/admin/folders')->assertStatus(403);
        $this->submit('/admin/folders', ['account' => (string) $this->ana->id, 'root' => 'main', 'path' => '', 'password' => self::PASSWORD])
            ->assertStatus(403);

        $this->signIn($this->admin);
        $grant = ['account' => (string) $this->ana->id, 'root' => 'main', 'path' => 'ana'];
        $this->submit('/admin/folders', $grant);
        $this->submit('/admin/folders', $grant + ['password' => 'not-the-password']);
        $this->assertSame(0, $this->db->table('account_folders')->countAllResults());

        $this->submit('/admin/folders', $grant + ['password' => self::PASSWORD]);
        $this->seeInDatabase('account_folders', ['user_id' => $this->ana->id, 'relative_path' => 'ana']);
        $this->seeInDatabase('audit_events', ['event' => 'folder.granted']);
    }

    public function testAMemberReachesOnlyTheGivenFolder(): void
    {
        $this->give($this->ana, 'ana');
        $this->signIn($this->ana);

        $page = $this->visit('/libraries/new?root=main&path=ana');
        $page->assertSee('films');
        $page->assertDontSee('secret');

        foreach (['', 'secret', 'secret/private', 'bob', 'ana/../secret', 'ana/../../root', 'no-such-folder'] as $path) {
            $this->submit('/libraries', $this->newLibrary($path));
            $this->assertSame(0, $this->db->table('libraries')->countAllResults(), "Reached \"{$path}\".");
        }

        // Outside the given folder, an existing and a missing folder look the same.
        foreach (['secret', 'no-such-folder'] as $path) {
            $this->submit('/libraries', $this->newLibrary($path));
            $this->assertSame(lang('Library.error.notGranted'), $_SESSION['error'] ?? null);
        }

        $this->submit('/libraries', $this->newLibrary('ana/films'));
        $this->seeInDatabase('libraries', ['name' => 'Films', 'owner_user_id' => $this->ana->id]);
        $this->seeInDatabase('library_folders', ['relative_path' => 'ana/films']);
    }

    public function testALinkCannotLeadOutOfTheGivenFolder(): void
    {
        symlink($this->root . '/secret', $this->root . '/ana/shortcut');
        $this->give($this->ana, 'ana');
        $this->signIn($this->ana);

        $this->visit('/libraries/new?root=main&path=ana')->assertDontSee('shortcut');
        $this->submit('/libraries', $this->newLibrary('ana/shortcut'));
        $this->submit('/libraries', $this->newLibrary('ana/shortcut/private'));

        $this->assertSame(0, $this->db->table('libraries')->countAllResults());
    }

    public function testALibraryIsPrivateToItsAccount(): void
    {
        $library = $this->anasLibrary();
        $folder  = (int) $this->db->table('library_folders')->get()->getRow()->id;
        $this->give($this->bob, 'bob');
        // Without a grant that reaches it, the library does not exist for bob.
        $this->restrictTo($this->bob);
        $this->signIn($this->bob);

        $this->visit('/libraries')->assertDontSee('Films');
        $this->assertNotFound(fn () => $this->visit("/libraries/{$library->id}"));

        foreach (['', '/scan', '/folders', "/folders/{$folder}/delete", '/sharing', '/purge-missing', '/delete'] as $action) {
            $this->assertNotFound(fn () => $this->submit("/libraries/{$library->id}{$action}", ['name' => 'Taken', 'password' => self::PASSWORD]));
        }

        $this->seeInDatabase('libraries', ['id' => $library->id, 'name' => 'Films']);
        $this->seeInDatabase('library_folders', ['id' => $folder]);
    }

    public function testAFolderOfAnotherLibraryCannotBeRemovedThroughOnesOwn(): void
    {
        $anas = $this->anasLibrary();
        $this->give($this->bob, 'bob');
        $this->signIn($this->bob);
        $this->submit('/libraries', $this->newLibrary('bob', 'Bobs'));
        $bobs   = $this->db->table('libraries')->where('name', 'Bobs')->get()->getRow();
        $folder = $this->db->table('library_folders')->where('library_id', $anas->id)->get()->getRow();

        $this->assertNotFound(fn () => $this->submit("/libraries/{$bobs->id}/folders/{$folder->id}/delete"));
        $this->seeInDatabase('library_folders', ['id' => $folder->id]);
    }

    public function testOnlyAGrantLetsOthersSeeAndNeverChange(): void
    {
        $library = $this->anasLibrary();
        $url     = "/libraries/{$library->id}";
        $this->restrictTo($this->bob);
        $this->signIn($this->ana);

        $this->submit("{$url}/sharing", ['accounts' => [(string) $this->bob->id]]);
        $this->assertSame(0, $this->db->table('library_shares')->countAllResults(), 'Sharing needs the password.');
        $this->submit("{$url}/sharing", ['accounts' => [(string) $this->bob->id], 'password' => self::PASSWORD]);

        // Sharing widens nothing any more: neither with the account nor with everyone.
        $this->signIn($this->bob);
        $this->assertNotFound(fn () => $this->visit($url));
        $this->signIn($this->ana);
        $this->submit("{$url}/sharing", ['everyone' => '1', 'password' => self::PASSWORD]);
        $this->signIn($this->bob);
        $this->assertNotFound(fn () => $this->visit($url));
        $this->visit('/libraries')->assertDontSee('Films');

        $this->restrictTo($this->bob, [['scope' => 'library', 'scope_id' => $library->id]]);
        $page = $this->visit($url);
        $page->assertSee('Films');
        $page->assertDontSee('ana/films');
        $page->assertDontSee(lang('Library.web.saveSharing'));

        foreach (['', '/scan', '/kind', '/sharing', '/delete'] as $action) {
            $this->submit($url . $action, ['name' => 'Taken', 'password' => self::PASSWORD])->assertStatus(403);
        }

        $this->visit("{$url}/folders/new")->assertStatus(403);

        // A disabled library disappears for everyone, and only an administrator turns it on again.
        $this->signIn($this->ana);
        $this->submit($url, ['name' => 'Films']);
        $this->signIn($this->bob);
        $this->assertNotFound(fn () => $this->visit($url));

        $this->signIn($this->admin);
        $this->submit($url, ['name' => 'Films', 'enabled' => '1']);
        $this->signIn($this->bob);
        $this->visit($url)->assertSee('Films');
    }

    public function testAnAdministratorManagesEveryLibraryWithinTheOwnersFolders(): void
    {
        $library = $this->anasLibrary();
        $this->signIn($this->admin);

        $this->visit('/libraries')->assertSee('Films');
        $this->submit("/libraries/{$library->id}/folders", ['root' => 'main', 'path' => 'secret']);
        $this->dontSeeInDatabase('library_folders', ['relative_path' => 'secret']);
        $this->submit("/libraries/{$library->id}/folders", ['root' => 'main', 'path' => 'ana/series']);
        $this->seeInDatabase('library_folders', ['relative_path' => 'ana/series']);
    }

    public function testANewFolderIsScannedAtOnce(): void
    {
        $library = $this->anasLibrary();
        $this->db->table('jobs')->delete(['dedupe_key' => ScanLibraryJob::TYPE . ':' . $library->id]);

        $this->submit("/libraries/{$library->id}/folders", ['root' => 'main', 'path' => 'ana/series']);

        $this->seeInDatabase('jobs', ['dedupe_key' => ScanLibraryJob::TYPE . ':' . $library->id]);
        $this->assertSame(lang('Library.web.folderAddedScanning'), $_SESSION['message'] ?? null);
    }

    public function testTheNameOfANewLibraryStartsAsTheChosenFolder(): void
    {
        $this->give($this->ana, 'ana');
        $this->signIn($this->ana);

        $this->visit('/libraries/new?root=main&path=ana/films')->assertSee('value="films"');
    }

    public function testScanAllQueuesOnlyTheLibrariesThePersonManages(): void
    {
        $library = $this->anasLibrary();
        $this->signIn($this->ana);

        $this->submit('/libraries/scan-all');
        $this->seeInDatabase('jobs', ['dedupe_key' => ScanLibraryJob::TYPE . ':' . $library->id]);
        $this->visit('/libraries')->assertSee(lang('Library.web.scanAll'));

        // Someone who cannot see the library queues nothing for it.
        $this->db->table('jobs')->where('dedupe_key', ScanLibraryJob::TYPE . ':' . $library->id)->delete();
        $this->give($this->bob, 'bob');
        $this->restrictTo($this->bob);
        $this->signIn($this->bob);
        $this->submit('/libraries/scan-all');
        $this->dontSeeInDatabase('jobs', ['dedupe_key' => ScanLibraryJob::TYPE . ':' . $library->id]);
    }

    public function testTheHeaderOffersAScanToWhoeverSetsUpLibrariesAndComesBackToTheSamePage(): void
    {
        $library = $this->anasLibrary();
        $this->signIn($this->ana);

        $this->visit('/movies')->assertSee('action="/libraries/scan-all"');
        $this->submit('/libraries/scan-all', ['return' => '/movies'])->assertRedirectTo('/movies');
        $this->seeInDatabase('jobs', ['dedupe_key' => ScanLibraryJob::TYPE . ':' . $library->id]);

        // Only a path of this site is followed.
        foreach (['https://evil.example/', '//evil.example/x', '/\\evil.example', 'movies'] as $return) {
            $this->submit('/libraries/scan-all', ['return' => $return])->assertRedirectTo('/libraries');
        }
    }

    public function testSomeoneWhoCannotSetUpLibrariesIsNotOfferedTheScan(): void
    {
        $this->signIn($this->bob);

        $this->visit('/movies')->assertDontSee('action="/libraries/scan-all"');
    }

    public function testScanAllNamesTheLibrariesItCouldNotScanInsteadOfCallingThemWaiting(): void
    {
        $library = $this->anasLibrary();
        $this->db->table('account_folders')->where('user_id', $this->ana->id)->delete();
        $this->db->table('account_folders')->insert(['user_id' => $this->ana->id, 'root_key' => 'main', 'relative_path' => 'elsewhere']);

        $this->db->table('jobs')->where('dedupe_key', ScanLibraryJob::TYPE . ':' . $library->id)->delete(); // the one made with the library
        $result = service('libraryAccess')->scanAll(new \Modules\Library\Services\Actor((int) $this->ana->id, false));
        $this->assertSame(['queued' => 0, 'managed' => 1, 'skipped' => [$library->name]], $result);

        $this->submit('/libraries/scan-all');
        $this->assertStringContainsString(lang('Library.web.scanAllSkipped', [$library->name]), $_SESSION['message'] ?? '');
        $this->assertStringNotContainsString(lang('Library.web.scanAllWaiting', [1]), $_SESSION['message'] ?? '');
        $this->dontSeeInDatabase('jobs', ['dedupe_key' => ScanLibraryJob::TYPE . ':' . $library->id]);
    }

    public function testTheOwnerScansAndDeletesWithoutTouchingMedia(): void
    {
        $library = $this->anasLibrary();
        $url     = "/libraries/{$library->id}";
        $this->signIn($this->ana);

        $this->submit("{$url}/scan");
        $this->seeInDatabase('jobs', ['dedupe_key' => ScanLibraryJob::TYPE . ':' . $library->id]);
        $this->visit($url)->assertSee(lang('Library.web.scanning'));

        $this->submit("{$url}/delete");
        $this->seeInDatabase('libraries', ['id' => $library->id]);
        $this->submit("{$url}/delete", ['password' => self::PASSWORD]);

        $this->dontSeeInDatabase('libraries', ['id' => $library->id]);
        $this->assertStringEqualsFile($this->root . '/ana/films/Movie (2001).mkv', 'original');
    }

    public function testTakingAFolderAwayDisablesTheLibrariesBuiltFromIt(): void
    {
        $library = $this->anasLibrary();
        $url     = "/libraries/{$library->id}";
        $grant   = (int) $this->db->table('account_folders')->get()->getRow()->id;
        // Creating the library queued its first scan; only what comes after counts here.
        $this->assertSame(1, $this->db->table('jobs')->where('type', ScanLibraryJob::TYPE)->countAllResults());
        $this->db->table('jobs')->truncate();
        $this->signIn($this->admin);

        $this->submit("/admin/folders/{$grant}/delete", ['password' => self::PASSWORD]);
        $this->seeInDatabase('libraries', ['id' => $library->id, 'enabled' => false]);
        $this->seeInDatabase('library_folders', ['library_id' => $library->id]);

        // Disabled, the library is out of her sight: she can neither turn it on nor scan it.
        $this->signIn($this->ana);
        $this->assertNotFound(fn () => $this->submit($url, ['name' => 'Films', 'enabled' => '1']));
        $this->seeInDatabase('libraries', ['id' => $library->id, 'enabled' => false]);
        $this->assertNotFound(fn () => $this->submit("{$url}/scan"));
        $this->assertSame(0, $this->db->table('jobs')->where('type', ScanLibraryJob::TYPE)->countAllResults());
    }

    public function testNamesAreUniquePerAccount(): void
    {
        $this->anasLibrary();
        $this->give($this->bob, 'bob');
        $this->signIn($this->bob);
        $this->submit('/libraries', $this->newLibrary('bob'));
        $this->assertSame(2, $this->db->table('libraries')->where('name', 'Films')->countAllResults());

        $this->signIn($this->ana);
        $this->submit('/libraries', $this->newLibrary('ana/series'));
        $this->assertSame(2, $this->db->table('libraries')->where('name', 'Films')->countAllResults());
    }

    public function testTheScanFormConfirmsEmptinessFolderByFolder(): void
    {
        $library = $this->anasLibrary();
        $url     = "/libraries/{$library->id}";
        $folder  = (int) $this->db->table('library_folders')->get()->getRow()->id;
        $this->db->table('jobs')->truncate();
        $this->signIn($this->ana);
        $this->visit($url)->assertSee('name="accept_empty[]" value="' . $folder . '"');

        // A folder that is not the library's confirms nothing and queues nothing.
        $this->assertNotFound(fn () => $this->submit("{$url}/scan", ['accept_empty' => [(string) ($folder + 99)]]));
        $this->assertSame(0, $this->db->table('jobs')->countAllResults());

        $this->submit("{$url}/scan", ['accept_empty' => [(string) $folder]]);

        $payload = json_decode($this->db->table('jobs')->get()->getRow()->payload, true);
        $this->assertSame([$folder], $payload['accept_empty']);
        $this->seeInDatabase('audit_events', ['event' => 'library.empty_confirmed', 'user_id' => $this->ana->id]);

        // While that scan waits, another confirmation is not taken, and the page says so.
        $this->submit("{$url}/scan", ['accept_empty' => [(string) $folder]]);
        $this->assertSame(lang('Library.web.scanAlreadyUnconfirmed'), $_SESSION['message'] ?? null);
    }

    public function testFilesAreFilteredByNameAndShownInPages(): void
    {
        $library = $this->anasLibrary();
        $url     = "/libraries/{$library->id}";
        $folder  = (int) $this->db->table('library_folders')->get()->getRow()->id;
        $names   = array_map(static fn (int $i): string => sprintf('Film %03d.mkv', $i), range(1, 150));

        foreach ([...$names, 'Z%under_score.mkv', 'Étoile.mkv'] as $name) {
            $this->db->table('media_files')->insert([
                'library_folder_id' => $folder, 'relative_path' => $name, 'size_bytes' => 1, 'modified_at' => '2026-12-01 10:00:00+00',
            ]);
        }

        $this->signIn($this->ana);
        $first = $this->visit($url);
        $first->assertSee('Film 001.mkv');
        $first->assertDontSee('Film 101.mkv');
        $first->assertSee(lang('Library.web.pageOf', ['1', '2']));
        $this->visit("{$url}?page=2")->assertSee('Film 101.mkv');
        // A page past the last one is the last one.
        $this->visit("{$url}?page=999")->assertSee(lang('Library.web.pageOf', ['2', '2']));

        $found = $this->visit("{$url}?q=film+14");
        $found->assertSee('Film 140.mkv');
        $found->assertDontSee('Film 001.mkv');
        $found->assertSee(lang('Library.web.matching', ['10']));

        // Wildcards are ordinary characters, and accents do not matter.
        $this->visit($url . '?q=' . urlencode('%under_'))->assertSee(lang('Library.web.matching', ['1']));
        $this->visit($url . '?q=etoile')->assertSee(lang('Library.web.matching', ['1']));
        $this->visit($url . '?q=nothing')->assertSee(lang('Library.web.matching', ['0']));
    }

    public function testTheOwnerChangesTheKindOnceNoScanIsWaiting(): void
    {
        $library = $this->anasLibrary();
        $url     = "/libraries/{$library->id}";
        $this->signIn($this->ana);

        // The first scan is still queued.
        $this->submit("{$url}/kind", ['kind' => 'shows']);
        $this->assertSame(lang('Library.error.scanActive'), $_SESSION['error'] ?? null);
        $this->seeInDatabase('libraries', ['id' => $library->id, 'kind' => 'movies']);

        $this->db->table('jobs')->truncate();
        $this->submit("{$url}/kind", ['kind' => 'movies']);
        $this->assertSame(0, $this->db->table('jobs')->countAllResults());

        $this->submit("{$url}/kind", ['kind' => 'cartoons']);
        $this->submit("{$url}/kind", ['kind' => 'shows']);

        $this->seeInDatabase('libraries', ['id' => $library->id, 'kind' => 'shows']);
        $payload = json_decode($this->db->table('jobs')->get()->getRow()->payload, true);
        $this->assertSame(['full', []], [$payload['kind'], $payload['accept_empty']]);
        $this->seeInDatabase('audit_events', ['event' => 'library.kind_changed', 'user_id' => $this->ana->id]);
    }

    private function signIn(User $account): void
    {
        $this->actingAs($account);
    }

    private function give(User $account, string $path): void
    {
        $this->db->table('account_folders')->insert(['user_id' => $account->id, 'root_key' => 'main', 'relative_path' => $path]);
    }

    /**
     * @return array<string, string>
     */
    private function newLibrary(string $path, string $name = 'Films'): array
    {
        return ['name' => $name, 'kind' => 'movies', 'root' => 'main', 'path' => $path];
    }

    private function assertRootRefused(string $error): void
    {
        $message = lang('Library.error.' . $error);
        $this->signIn($this->admin);

        foreach (['/libraries/new', '/admin/folders'] as $address) {
            $this->visit($address . '?root=main&path=')->assertRedirectTo($address);
            $this->assertSame($message, $_SESSION['error'] ?? null);
            $this->visit($address)->assertSee($message);
        }

        $this->submit('/libraries', $this->newLibrary(''));
        $this->assertSame($message, $_SESSION['error'] ?? null);
        $this->assertSame(0, $this->db->table('libraries')->countAllResults());
    }

    private function anasLibrary(): Library
    {
        $this->give($this->ana, 'ana');
        $this->signIn($this->ana);
        $this->submit('/libraries', $this->newLibrary('ana/films'));

        return service('libraries')->all()[0];
    }

    public function testThePagesSayWhenNoMediaRootIsConfigured(): void
    {
        config(Pms::class)->mediaRoots = '';
        $this->signIn($this->admin);

        foreach (['/libraries/new', '/admin/folders'] as $address) {
            $page = $this->visit($address);
            $page->assertStatus(200);
            $page->assertSee(lang('Library.web.noRoots'));
        }
    }

    public function testAMissingMediaRootIsExplained(): void
    {
        config(Pms::class)->mediaRoots = 'main:' . $this->root . '/unmounted';

        $this->assertRootRefused('rootMissing');
    }

    public function testAnUnreadableMediaRootIsExplained(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root can read everything.');
        }

        chmod($this->root, 0o111);

        try {
            $this->assertRootRefused('rootUnreadable');
        } finally {
            chmod($this->root, 0o755);
        }
    }

    /**
     * In a process of its own, because open_basedir cannot be lifted again.
     * PHP warns about a forbidden path, which ends a request with a 500.
     */
    #[RunInSeparateProcess]
    public function testAMediaRootOutsideOpenBasedirIsExplained(): void
    {
        config(Pms::class)->mediaRoots = 'main:/etc';
        // The test bootstrap maps this namespace to "/", which the restriction forbids to search.
        service('autoloader')->removeNamespace('Tests\Support');
        Services::resetSingle('locator');
        ini_set('open_basedir', implode(PATH_SEPARATOR, [ROOTPATH, sys_get_temp_dir(), '/var/cache/pms']));

        $this->assertRootRefused('rootBlocked');
    }

    /**
     * @param callable(): TestResponse $request
     */
    private function assertNotFound(callable $request): void
    {
        try {
            $request()->assertStatus(404);
        } catch (PageNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }
}
