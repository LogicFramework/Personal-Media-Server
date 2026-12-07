<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use Config\Pms;
use Config\Services;
use Modules\Identity\Tests\Support\IdentityTestCase;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\Worker;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Tests\Support\FakeProber;
use Modules\Library\Tests\Support\TemporaryDirectory;
use Modules\Metadata\Tests\Support\FakeTmdb;

/**
 * Pictures come from this server only (MET-02), to those who may see the title,
 * and TMDB is credited (MET-03).
 *
 * @internal
 */
final class ArtworkPagesTest extends IdentityTestCase
{
    private const NOTICE = 'This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.';

    private TemporaryDirectory $media;
    private FakeTmdb $tmdb;
    private User $ana;
    private User $bob;

    /** @var array<int, int> profile id by account id */
    private array $profileOf = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->media = new TemporaryDirectory();
        $this->media->file('root/ana/Star Wars (1977).mkv', 'film');
        config(Pms::class)->mediaRoots = 'main:' . $this->media->path . '/root';
        $this->tmdb                    = new FakeTmdb($this->media->path . '/cache');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->freshServices();
        Services::injectMock('mediaProber', new FakeProber());

        $this->ana = $this->createAccount('anamaria');
        $this->bob = $this->createAccount('bogdan');

        foreach ([$this->ana, $this->bob] as $account) {
            $this->profileOf[(int) $account->id] = $this->createProfile($account, 'Main')->id;
        }

        $library = service('libraries')->create('Films', LibraryKind::Movies, null, (int) $this->ana->id);
        service('libraries')->addFolder($library->id, 'main', 'ana');
        service('libraryScanner')->scan($library->id, ScanKind::Incremental);
        // Called directly: other tests take the scan's listeners away.
        service('catalogLinker')->linkLibrary($library->id);
        $worker = new Worker(service('jobQueue'), config(Jobs::class), $this->db);

        while ($worker->runNext(['default'], static fn (): bool => false) !== null) {
            // The lookup that linking announced.
        }
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();
        Services::resetSingle('mediaProber');
        Services::resetSingle('libraryScanner');
        $this->media->remove();

        parent::tearDown();
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['libraries', 'libraryAccess', 'jobQueue', 'accounts', 'auditLog', 'catalog', 'catalogLinker', 'fileMatching', 'libraryScanner'] as $name) {
            Services::resetSingle($name);
        }
    }

    public function testPagesShowLocalPicturesAndNeverPointToTmdb(): void
    {
        $title = (int) $this->db->table('titles')->get()->getRowArray()['id'];
        $this->signIn($this->ana);

        foreach (['movies' => 'poster', "titles/{$title}" => 'poster'] as $path => $kind) {
            $body = html_entity_decode((string) $this->visit($path)->response()->getBody(), ENT_QUOTES | ENT_HTML5);
            $this->assertStringContainsString('src="/images/' . $this->imageId($kind) . '"', $body, $path);
            $this->assertStringNotContainsString('tmdb.org', $body, $path);
        }

        $this->visit("titles/{$title}")->assertSee('A farm boy leaves home.');
    }

    public function testAPictureIsDeliveredByNginxToThoseWhoMaySeeTheTitle(): void
    {
        $path = 'images/' . $this->imageId('poster');

        $this->visit($path)->assertRedirectTo(site_url('login'));

        $this->signIn($this->ana);
        $picture = $this->visit($path);
        $picture->assertStatus(200);
        $this->assertStringStartsWith('/_cache/artwork/', $picture->response()->getHeaderLine('X-Accel-Redirect'));
        $this->assertSame('image/jpeg', $picture->response()->getHeaderLine('Content-Type'));
        $this->assertSame('private, max-age=86400', $picture->response()->getHeaderLine('Cache-Control'));
        $this->assertSame('', (string) $picture->response()->getBody());
        $this->assertNotFound('images/999999');
        $this->assertNotFound('images/99999999999999999999999');

        $this->signIn($this->bob);
        $this->assertNotFound($path);
    }

    public function testACollectionPictureIsDeliveredToThoseWhoMaySeeAMovieOfIt(): void
    {
        $title = (int) $this->db->table('titles')->get()->getRowArray()['id'];
        $this->db->table('collections')->insert([
            'tmdb_id' => 230, 'name' => 'Star Wars Collection', 'sort_name' => 'star wars collection',
            'search_name' => 'star wars collection', 'fetched_at' => '2026-12-01 00:00:00+00',
        ]);
        $collection = (int) $this->db->insertID();
        $this->db->table('titles')->where('id', $title)->update(['collection_id' => $collection, 'collection_checked' => true]);

        $image = imagecreatetruecolor(4, 6);
        ob_start();
        imagejpeg($image);
        $stored = service('artworkStore')->write('a collection picture', (string) ob_get_clean());
        $this->db->table('images')->insert([
            'collection_id' => $collection, 'kind' => 'poster', 'remote_path' => '/collection.jpg',
            'local_name' => $stored['name'], 'fetched_at' => '2026-12-01 00:00:00+00',
        ]);
        $path = 'images/' . $this->db->insertID();

        $this->visit($path)->assertRedirectTo(site_url('login'));

        $this->signIn($this->ana);
        $picture = $this->visit($path);
        $picture->assertStatus(200);
        $this->assertSame('/_cache/' . $stored['name'], $picture->response()->getHeaderLine('X-Accel-Redirect'));

        // Not those who see no movie of the collection.
        $this->signIn($this->bob);
        $this->assertNotFound($path);
    }

    public function testAboutCreditsTmdb(): void
    {
        $this->visit('about')->assertRedirectTo(site_url('login'));

        $this->signIn($this->bob);
        $page = $this->visit('about');
        $page->assertStatus(200);
        $body = (string) $page->response()->getBody();
        $this->assertStringContainsString(self::NOTICE, $body);
        $this->assertStringNotContainsString('src="http', $body);
        $this->visit('movies')->assertSee('href="/about"');
    }

    private function imageId(string $kind): int
    {
        return (int) $this->db->table('images')->where('kind', $kind)->get()->getRowArray()['id'];
    }

    private function signIn(User $account): void
    {
        $this->actingAs($account);
        $this->submit('profiles/' . $this->profileOf[(int) $account->id] . '/select');
    }

    private function assertNotFound(string $path): void
    {
        try {
            $this->visit($path)->assertStatus(404);
        } catch (PageNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }
}
