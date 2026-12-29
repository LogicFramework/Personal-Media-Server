<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Config\Encryption;
use Config\Pms;
use Config\Services as AppServices;
use Modules\Admin\Config\Services;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Services\Reachability;
use Modules\Admin\Services\TmdbSetup;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\AuthenticationException;
use Modules\Metadata\Services\TmdbTokenStore;

/**
 * The assistant after the first administrator (/welcome): it leads through what the
 * administration pages already do, and comes up by itself until it is closed.
 *
 * @internal
 */
final class WelcomeTest extends AdminTestCase
{
    private const TOKEN = 'eyJhbGciOiJIUzI1NiJ9.eyJhdWQiOiJ4In0.signature-of-the-token';

    private ?\Throwable $refusal = null;

    protected function freshServices(): void
    {
        parent::freshServices();
        config(Encryption::class)->key     = str_repeat('k', 32);
        config(Metadata::class)->tmdbToken = '';

        foreach (['encrypter', 'tmdbSetup'] as $name) {
            AppServices::resetSingle($name);
        }

        AppServices::injectMock('tmdbSetup', new TmdbSetup(service('auditLog'), function (): void {
            if ($this->refusal !== null) {
                throw $this->refusal;
            }
        }));
    }

    public function testOnlyAdministratorsGetIn(): void
    {
        $this->watchAs($this->ana);

        foreach (['welcome', 'welcome/library', 'welcome/tmdb', 'welcome/ready'] as $path) {
            $this->assertSame(403, $this->visit($path)->response()->getStatusCode(), $path);
        }

        foreach (['welcome/library', 'welcome/tmdb', 'welcome/skip/tmdb', 'welcome/finish', 'welcome/later', 'admin/setup/assistant'] as $path) {
            $this->assertSame(403, $this->submit($path, ['name' => 'Mine', 'kind' => 'movies', 'root' => 'main', 'path' => ''])->response()->getStatusCode(), $path);
        }

        // Nothing was started, closed or made.
        $this->assertFalse(Services::setupChecklist()->isOpen());
        $this->assertSame([], $this->db->table('settings')->where('class', 'Welcome')->get()->getResultArray());
        $this->assertCount(1, service('libraries')->all());
    }

    public function testTheStartGoesToTheStepToResume(): void
    {
        $this->watchAs($this->admin);

        $this->assertStringEndsWith('/welcome/tmdb', (string) $this->visit('welcome')->getRedirectUrl());

        $this->removeLibraries();

        $this->assertStringEndsWith('/welcome/library', (string) $this->visit('welcome')->getRedirectUrl());
    }

    public function testTheLibraryStepCreatesALibraryAndQueuesItsScan(): void
    {
        $this->watchAs($this->admin);
        $this->removeLibraries();

        $page = $this->body('welcome/library?root=main&path=bob/films');
        $this->assertStringContainsString('Step 2 of 5', $page);
        $this->assertStringContainsString('name="name"', $page);
        // Nothing to go on to yet.
        $this->assertStringNotContainsString('href="/welcome/tmdb"', $page);

        $response = $this->submit('welcome/library', ['root' => 'main', 'path' => 'bob/films', 'name' => 'Films', 'kind' => 'movies']);

        $this->assertStringEndsWith('/welcome/library', (string) $response->getRedirectUrl());
        $libraries = service('libraries')->all();
        $this->assertCount(1, $libraries);
        $this->assertSame('Films', $libraries[0]->name);
        $this->assertSame(1, $this->db->table('jobs')->where('type', ScanLibraryJob::TYPE)->countAllResults());

        $page = $this->body('welcome/library');
        $this->assertStringContainsString('Films', $page);
        $this->assertStringContainsString('href="/welcome/tmdb"', $page);
    }

    public function testALibraryThatCannotBeMadeSaysWhy(): void
    {
        $this->watchAs($this->admin);

        $response = $this->submit('welcome/library', ['root' => 'main', 'path' => 'bob/films', 'name' => '', 'kind' => 'movies']);

        $this->assertStringContainsString('/welcome/library?', (string) $response->getRedirectUrl());
        $this->assertNotSame('', $this->flashed('error'));
        $this->assertCount(1, service('libraries')->all());
    }

    public function testWithoutAMediaFolderTheLibraryStepSaysWhatToSet(): void
    {
        $this->watchAs($this->admin);
        $this->removeLibraries();
        config(Pms::class)->mediaRoots = '';
        $this->freshServices();

        $page = $this->body('welcome/library');

        $this->assertStringContainsString('PMS_MEDIA_PATH', $page);
        $this->assertStringNotContainsString('name="name"', $page);
    }

    public function testATokenIsSavedAndLeadsOn(): void
    {
        $this->watchAs($this->admin);

        $response = $this->submit('welcome/tmdb', ['tmdb_token' => self::TOKEN]);

        $this->assertStringEndsWith('/welcome/devices', (string) $response->getRedirectUrl());
        $this->assertSame(self::TOKEN, TmdbTokenStore::read());
    }

    public function testABadTokenStaysOnTheStepAndIsNotPutBackInThePage(): void
    {
        $this->watchAs($this->admin);
        $this->refusal = new AuthenticationException('no');

        $response = $this->submit('welcome/tmdb', ['tmdb_token' => self::TOKEN]);

        $this->assertStringEndsWith('/welcome/tmdb', (string) $response->getRedirectUrl());
        $this->assertSame('', TmdbTokenStore::read());
        $this->assertStringNotContainsString(self::TOKEN, $this->body('welcome/tmdb'));
        $this->assertSame('tmdb', Services::setupChecklist()->resumeStep());
    }

    public function testSkippingTmdbGoesToDevicesAndIsRemembered(): void
    {
        $this->watchAs($this->admin);

        $response = $this->submit('welcome/skip/tmdb');

        $this->assertStringEndsWith('/welcome/devices', (string) $response->getRedirectUrl());
        $this->assertSame('devices', Services::setupChecklist()->resumeStep());

        // Only the optional steps can be skipped.
        $this->expectException(PageNotFoundException::class);
        $this->submit('welcome/skip/library');
    }

    public function testFinishAndLaterBothCloseTheAssistant(): void
    {
        $this->watchAs($this->admin);
        $this->visit('welcome');
        $this->assertTrue(Services::setupChecklist()->isOpen());

        $this->assertStringEndsWith('/admin/setup', (string) $this->submit('welcome/later')->getRedirectUrl());
        $this->assertFalse(Services::setupChecklist()->isOpen());

        $this->db->table('settings')->where('class', 'Welcome')->delete();
        $this->freshServices();
        $this->visit('welcome');
        $this->assertTrue(Services::setupChecklist()->isOpen());

        $this->submit('welcome/finish');
        $this->assertFalse(Services::setupChecklist()->isOpen());
        // Opening it again by hand does not make it come up by itself again.
        $this->visit('welcome');
        $this->assertFalse(Services::setupChecklist()->isOpen());
    }

    public function testAnAdministratorLandsOnTheAssistantUntilItIsClosed(): void
    {
        $this->watchAs($this->ana);
        $this->assertNull($this->visit('/')->getRedirectUrl());

        // An installation where the assistant never started: the start page as always.
        $this->watchAs($this->admin);
        $this->assertNull($this->visit('/')->getRedirectUrl());

        // The first administrator's setup leads to /welcome, which starts it.
        $this->visit('welcome');
        $this->watchAs($this->ana);
        $this->assertNull($this->visit('/')->getRedirectUrl());
        $this->watchAs($this->admin);
        $this->assertStringEndsWith('/welcome', (string) $this->visit('/')->getRedirectUrl());
        // Only the start page: every other page stays reachable.
        $this->visit('admin/users')->assertStatus(200);

        $this->submit('welcome/later');

        $this->assertNull($this->visit('/')->getRedirectUrl());
        // Closed, but still there for whoever opens it.
        $this->visit('welcome/tmdb')->assertStatus(200);
        $this->assertStringEndsWith('/welcome/library', (string) $this->submit('admin/setup/assistant')->getRedirectUrl());
    }

    public function testTheReadyStepShowsFailedChecksWithTheirAdvice(): void
    {
        $this->watchAs($this->admin);
        Services::healthReports()->record([
            CheckResult::ok('Database', 'Answers quickly'),
            CheckResult::failed('Cache folder', 'Make it writable for www-data'),
        ]);

        $page = $this->body('welcome/ready');

        $this->assertStringContainsString('Step 5 of 5', $page);
        $this->assertStringContainsString('Cache folder', $page);
        $this->assertStringContainsString('Make it writable for www-data', $page);
        $this->assertStringNotContainsString('Answers quickly', $page);
        $this->assertStringContainsString('welcome-ready.js', $page);
    }

    public function testTheReadyStepAsksForACheckWhenNoneWasRecorded(): void
    {
        $this->watchAs($this->admin);

        $this->body('welcome/ready');

        $this->assertSame(1, $this->db->table('jobs')->where('type', 'health_check')->countAllResults());
    }

    public function testTheDevicesStepSaysWhatIsTrueNow(): void
    {
        $this->watchAs($this->admin);

        $this->reachableAs('http://localhost:7890/', false);
        $page = $this->body('welcome/devices');
        $this->assertStringContainsString('Step 4 of 5', $page);
        $this->assertStringContainsString('PMS_LAN=yes', $page);
        $this->assertStringNotContainsString('/welcome/certificate', $page);

        $this->reachableAs('https://192.168.1.10:8443/', true);
        $page = $this->body('welcome/devices');
        $this->assertStringContainsString('/welcome/certificate', $page);
        $this->assertStringContainsString('192.168.1.10:8443', $page);
        $this->assertStringContainsString('iPhone', $page);
        $this->assertStringContainsString('Google Cast', $page);
        $this->assertStringNotContainsString('PMS_LAN=yes', $page);

        $this->reachableAs('https://pms.example.com/', false);
        $page = $this->body('welcome/devices');
        $this->assertStringNotContainsString('/welcome/certificate', $page);
        $this->assertStringNotContainsString('PMS_LAN=yes', $page);
        $this->assertStringContainsString('pms.example.com', $page);
    }

    public function testOpeningTheDevicesStepDoesNotPassItButContinueDoes(): void
    {
        $this->watchAs($this->admin);
        Services::setupChecklist()->pass('tmdb');

        $this->body('welcome/devices');
        $this->assertSame('devices', Services::setupChecklist()->resumeStep());

        $this->assertStringEndsWith('/welcome/ready', (string) $this->submit('welcome/skip/devices')->getRedirectUrl());
        $this->assertSame('ready', Services::setupChecklist()->resumeStep());
    }

    public function testTheCertificateIsServedOnlyWithTheOwnAuthorityAndOnlyToAdministrators(): void
    {
        $this->reachableAs('https://192.168.1.10/', true);

        $this->watchAs($this->ana);
        $this->assertSame(403, $this->visit('welcome/certificate')->response()->getStatusCode());

        $this->watchAs($this->admin);
        $response = $this->visit('welcome/certificate')->response();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/x-x509-ca-cert', $response->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="pms-root-ca.crt"', $response->getHeaderLine('Content-Disposition'));
        $this->assertStringStartsWith('-----BEGIN CERTIFICATE-----', (string) $response->getBody());

        $this->reachableAs('http://localhost:7890/', false);
        $this->expectException(PageNotFoundException::class);
        $this->visit('welcome/certificate');
    }

    private function reachableAs(string $address, bool $ownAuthority): void
    {
        $file = $this->media->path . '/root.crt';
        file_put_contents($file, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");

        AppServices::injectMock('reachability', new Reachability($address, $ownAuthority, $file));
    }

    private function removeLibraries(): void
    {
        foreach (service('libraries')->all() as $library) {
            service('libraries')->delete($library->id);
        }
    }
}
