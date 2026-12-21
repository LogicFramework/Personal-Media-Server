<?php

declare(strict_types=1);

namespace Modules\Catalog\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use Config\Pms;
use Config\Services;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Tests\Support\IdentityTestCase;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Services\Library;
use Modules\Library\Tests\Support\FakeProber;
use Modules\Library\Tests\Support\TemporaryDirectory;

/**
 * The movie, show and title pages: an account sees only what its libraries hold
 * (LIB-11, LIB-13).
 *
 * @internal
 */
final class CatalogPagesTest extends IdentityTestCase
{
    private TemporaryDirectory $media;
    private string $root;
    private User $admin;
    private User $ana;
    private User $bob;
    private Library $films;

    protected function setUp(): void
    {
        parent::setUp();

        $this->media = new TemporaryDirectory();
        $this->root  = $this->media->path . '/root';

        $files = [
            'ana/films/Hidden Orchard (2001).mkv',
            'ana/series/Secret Harbor/Season 1/Secret Harbor - S01E01 - Low Tide.mkv',
            'bob/films/Open Road (1999).mkv',
        ];

        foreach ($files as $file) {
            $this->media->file('root/' . $file, $file);
        }

        config(Pms::class)->mediaRoots = 'main:' . $this->root;
        $this->freshServices();
        Services::injectMock('mediaProber', new FakeProber());

        $this->admin = $this->createAccount('keeper', AccountService::ROLE_ADMIN);
        $this->ana   = $this->createAccount('anamaria');
        $this->bob   = $this->createAccount('bogdan');

        $this->films = $this->scanned($this->ana, 'Films', LibraryKind::Movies, 'ana/films');
        $series      = $this->scanned($this->ana, 'Series', LibraryKind::Shows, 'ana/series');
        $bobs        = $this->scanned($this->bob, 'Bobs', LibraryKind::Movies, 'bob/films');

        // Visibility is by grant: each member is given exactly their own libraries.
        $this->restrictTo($this->ana, [['scope' => 'library', 'scope_id' => $this->films->id], ['scope' => 'library', 'scope_id' => $series->id]]);
        $this->restrictTo($this->bob, [['scope' => 'library', 'scope_id' => $bobs->id]]);
    }

    protected function tearDown(): void
    {
        Services::resetSingle('mediaProber');
        Services::resetSingle('libraryScanner');
        $this->media->remove();

        parent::tearDown();
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        $services = [
            'libraries', 'libraryAccess', 'folderAccess', 'folderGrants', 'librarySharing', 'jobQueue', 'accounts', 'auditLog', 'catalog', 'catalogLinker', 'fileMatching', 'libraryScanner',
            'catalogBrowser', 'titleArtwork', 'catalogMetadata', 'titleFacts', 'profileLists', 'stateOverview', 'viewing', 'continueList', 'watchHistory', 'nextUp', 'watchProgress',
            'titleCards', 'titleList', 'homeContent', 'titlePages', 'searchResults',
        ];

        foreach ($services as $name) {
            Services::resetSingle($name);
        }
    }

    public function testNobodyBrowsesWithoutSigningIn(): void
    {
        $id = $this->titleId('Hidden Orchard');

        foreach (['movies', 'shows', "titles/{$id}"] as $path) {
            $this->visit($path)->assertRedirectTo(site_url('login'));
        }

        $this->actingAs($this->ana);
        $this->visit("titles/{$id}")->assertStatus(200);
    }

    public function testListsAndPagesShowOnlyWhatTheAccountMaySee(): void
    {
        $this->signIn($this->ana);
        $movies = $this->visit('movies');
        $movies->assertSee('Hidden Orchard');
        $movies->assertDontSee('Open Road');
        $this->visit('shows')->assertSee('Secret Harbor');

        $this->signIn($this->bob);
        $movies = $this->visit('movies');
        $movies->assertSee('Open Road');
        $movies->assertDontSee('Hidden Orchard');
        $this->visit('shows')->assertDontSee('Secret Harbor');

        // The movie, the show, its season and its episode alike.
        foreach ($this->privateIds() as $id) {
            $this->assertNotFound("titles/{$id}");
        }

        $this->assertNotFound('titles/999999');
        $this->assertNotFound('titles/99999999999999999999999');
    }

    public function testAGrantShowsTheTitlesAndTakingItBackHidesThem(): void
    {
        $movie = $this->titleId('Hidden Orchard');
        $this->signIn($this->bob);
        $this->assertNotFound("titles/{$movie}");
        service('accessGrants')->add((int) $this->bob->id, [['scope' => 'library', 'scope_id' => $this->films->id]], null, null, 'test');

        $this->visit('movies')->assertSee('Hidden Orchard');
        $this->visit("titles/{$movie}")->assertSee('Hidden Orchard (2001).mkv');
        // Granting one library grants no other.
        $this->visit('shows')->assertDontSee('Secret Harbor');
        $this->assertNotFound('titles/' . $this->titleId('Secret Harbor', 'show'));

        // A disabled library disappears for those it is granted to.
        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => false]);
        $this->visit('movies')->assertDontSee('Hidden Orchard');
        $this->assertNotFound("titles/{$movie}");

        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => true]);
        $this->visit("titles/{$movie}")->assertStatus(200);

        $this->restrictTo($this->bob);
        $this->assertNotFound("titles/{$movie}");

        // Neither the old share-with-everyone flag nor a share with the account widens anything.
        $this->db->table('libraries')->where('id', $this->films->id)->update(['shared_all' => true]);
        $this->db->table('library_shares')->insert(['library_id' => $this->films->id, 'user_id' => $this->bob->id]);
        $this->assertNotFound("titles/{$movie}");
        $this->visit('movies')->assertDontSee('Hidden Orchard');
    }

    public function testAnAdministratorSeesEveryLibrary(): void
    {
        $this->signIn($this->admin);

        $movies = $this->visit('movies');
        $movies->assertSee('Hidden Orchard');
        $movies->assertSee('Open Road');
        $this->visit('titles/' . $this->titleId('Secret Harbor', 'show'))->assertSee('Low Tide');
    }

    public function testAShowPageListsEpisodesAndSeasonsAndEpisodesLeadToIt(): void
    {
        [, $show, $season, $episode] = $this->privateIds();
        $this->signIn($this->ana);

        $page = $this->visit("titles/{$show}");
        $page->assertSee(lang('Catalog.season', [1]));
        $page->assertSee(lang('Catalog.episode', [1]));
        $page->assertSee('Low Tide');
        // File names, not folders.
        $page->assertDontSee('ana/series');
        $page->assertDontSee('Season 1/');

        foreach ([$season, $episode] as $id) {
            $this->visit("titles/{$id}")->assertRedirectTo(site_url($id === $season
                ? "titles/{$show}?season=1#episodes"
                : "titles/{$show}?season=1#episode-{$episode}"));
        }
    }

    public function testMissingFilesAreMarkedAndTitlesWithoutFilesAreNotShown(): void
    {
        $movie = $this->titleId('Hidden Orchard');
        $this->db->table('media_files')->where('relative_path', 'Hidden Orchard (2001).mkv')
            ->update(['status' => 'missing', 'missing_since' => '2026-01-01 00:00:00+00']);
        $this->signIn($this->ana);

        // Not listed, but kept: its page still says what happened, and a file that comes back brings it back.
        $this->visit('movies')->assertDontSee('Hidden Orchard');
        $this->visit("titles/{$movie}")->assertSee(lang('Catalog.statuses.missing'));
        $this->db->table('media_files')->where('relative_path', 'Hidden Orchard (2001).mkv')
            ->update(['status' => 'present', 'missing_since' => null]);
        $this->visit('movies')->assertSee('Hidden Orchard');
        $this->db->table('media_files')->where('relative_path', 'Hidden Orchard (2001).mkv')
            ->update(['status' => 'missing', 'missing_since' => '2026-01-01 00:00:00+00']);

        service('libraries')->purgeMissing($this->films->id);

        $this->visit('movies')->assertDontSee('Hidden Orchard');
        $this->assertNotFound("titles/{$movie}");
    }

    public function testNamesAreEscaped(): void
    {
        $id = $this->titleId('Hidden Orchard');
        $this->db->table('titles')->where('id', $id)->update(['name' => '<img src=x onerror=alert(1)>']);
        $this->signIn($this->ana);

        foreach (['movies', "titles/{$id}"] as $path) {
            $body = (string) $this->visit($path)->response()->getBody();
            $this->assertStringNotContainsString('<img src=x', $body);
            $this->assertStringContainsString('&lt;img src=x', $body);
        }
    }

    public function testLongListsArePaged(): void
    {
        for ($i = 1; $i <= 65; $i++) {
            $name = sprintf('Zeta %03d', $i);
            touch($this->media->file("root/ana/films/{$name} (2000).mkv", $name), time() - 3600);
        }

        $this->scan($this->films);
        $this->signIn($this->ana);

        // The collection, without the row of the newest above it.
        $found = function (array $query = []): string {
            $response = $this->send('GET', 'movies', $query === [] ? null : $query);
            $html     = (string) $response->response()->getBody();

            return substr($html, (int) strpos($html, '<div id="results">'));
        };

        $first = $found();
        $this->assertStringContainsString('Hidden Orchard', $first);
        $this->assertStringNotContainsString('Zeta 065', $first);
        $this->assertStringContainsString('Zeta 065', $found(['page' => '2']));
        $this->assertStringContainsString('Zeta 065', $found(['page' => '900']));
        $this->assertStringContainsString('Hidden Orchard', $found(['page' => ['x']]));
    }

    public function testThePagesSpeakRomanian(): void
    {
        service('profiles')->update($this->ana, ['locale' => 'ro']);
        $this->signIn($this->ana);

        $this->visit('titles/' . $this->titleId('Secret Harbor', 'show'))->assertSee('Sezonul 1');

        $keys = static fn (string $locale): array => require ROOTPATH . "modules/Catalog/Language/{$locale}/Catalog.php";
        $this->assertSame(array_keys($keys('en')), array_keys($keys('ro')));
        $this->assertSame(array_keys($keys('en')['statuses']), array_keys($keys('ro')['statuses']));
    }

    private function scanned(User $owner, string $name, LibraryKind $kind, string $folder): Library
    {
        $library = service('libraries')->create($name, $kind, null, (int) $owner->id);
        service('libraries')->addFolder($library->id, 'main', $folder);
        $this->scan($library);

        return $library;
    }

    private function scan(Library $library): void
    {
        service('libraryScanner')->scan($library->id, ScanKind::Incremental);
        service('catalogLinker')->linkLibrary($library->id);
    }

    private function signIn(User $account): void
    {
        $this->actingAs($account);
    }

    private function titleId(string $name, string $kind = 'movie'): int
    {
        $row = $this->db->table('titles')->where(['name' => $name, 'kind' => $kind])->get()->getRowArray();
        $this->assertNotNull($row, "No {$kind} named {$name}.");

        return (int) $row['id'];
    }

    /**
     * @return array{int, int, int, int} Ana's movie, show, season and episode
     */
    private function privateIds(): array
    {
        $id = fn (string $kind): int => (int) $this->db->table('titles')->where('kind', $kind)->get()->getRowArray()['id'];

        return [$this->titleId('Hidden Orchard'), $id('show'), $id('season'), $id('episode')];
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
