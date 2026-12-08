<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\Shield\Entities\User;
use Config\Pms;
use Config\Services;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Tests\Support\IdentityTestCase;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\Worker;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;
use Modules\Library\Tests\Support\FakeProber;
use Modules\Library\Tests\Support\TemporaryDirectory;
use Modules\Metadata\Jobs\ScheduleMetadataJob;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * Corrections by an administrator (REC-06) survive rescans and refreshes
 * (REC-07, T4.5).
 *
 * @internal
 */
final class CorrectionTest extends IdentityTestCase
{
    private TemporaryDirectory $media;
    private FakeTmdb $tmdb;
    private User $admin;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->media = new TemporaryDirectory();
        mkdir($this->media->path . '/root/films', recursive: true);
        mkdir($this->media->path . '/root/tv', recursive: true);
        config(Pms::class)->mediaRoots = 'main:' . $this->media->path . '/root';
        $this->tmdb                    = new FakeTmdb($this->media->path . '/cache');
        $this->freshServices();
        Services::injectMock('mediaProber', new FakeProber());

        $this->admin  = $this->createAccount('anamaria', AccountService::ROLE_ADMIN);
        $this->member = $this->createAccount('bogdan');
        $this->createProfile($this->admin, 'Main');
        $this->createProfile($this->member, 'Main');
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

        $names = [
            'libraries', 'libraryAccess', 'jobQueue', 'accounts', 'auditLog', 'catalog', 'catalogBrowser', 'catalogLinker', 'catalogCorrection',
            'titleCorrections', 'fileMatching', 'libraryScanner', 'reviewQueue', 'catalogMetadata',
        ];

        foreach ($names as $name) {
            Services::resetSingle($name);
        }
    }

    public function testOnlyAdministratorsMayCorrect(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $library = $this->films();
        service('libraryAccess')->share(new Actor((int) $this->admin->id, true), $library->id, false, [(int) $this->member->id]);
        $title = $this->movie('Star Wars')['id'];
        $file  = $this->fileId('Star Wars (1977).mkv');

        $this->visit('admin/review')->assertRedirectTo(site_url('login'));
        $this->signIn($this->member);

        foreach (['admin/review', "admin/titles/{$title}/match", 'admin/files', "admin/files/{$file}"] as $page) {
            $this->visit($page)->assertStatus(403);
        }

        foreach (["admin/titles/{$title}/automatic", "admin/titles/{$title}/edit", "admin/files/{$file}/ignore"] as $action) {
            $this->submit($action, ['name' => 'Mine'])->assertStatus(403);
        }

        $this->assertSame('Star Wars', $this->movie('Star Wars')['name']);
        $this->assertSame('matched', $this->state($file));
        $this->assertStringNotContainsString('href="/admin/', (string) $this->visit("titles/{$title}")->response()->getBody());

        $this->signIn($this->admin);

        foreach (['admin/review', "admin/titles/{$title}/match", 'admin/files', "admin/files/{$file}"] as $page) {
            $this->visit($page)->assertStatus(200);
        }

        $this->visit("titles/{$title}")->assertSee("href=\"/admin/titles/{$title}/match\"");
    }

    public function testTheReviewPageFindsAnyTitleByName(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->films();
        $title = $this->movie('Star Wars')['id'];

        $this->signIn($this->admin);
        $page = $this->visit('admin/review');
        $page->assertSee('Nothing waits here.');
        $page->assertSee('Use the search above');
        $page = $this->visit('admin/review?q=star');
        $page->assertSee('Star Wars');
        $page->assertSee('Matched');
        $page->assertSee("href=\"/admin/titles/{$title}/match\"");
        $page->assertSee('Correct');
        $this->visit('admin/review?q=zzzz')->assertSee('Nothing has that name.');

        $this->signIn($this->member);
        $this->visit('admin/review?q=star')->assertStatus(403);
    }

    public function testAChosenRecordSurvivesRescansAndRefresh(): void
    {
        $this->film('Open Road (1999).mkv');
        $this->tmdb->movie(21, 'Open Water', '1999-01-01');
        $library = $this->films();
        $title   = (int) $this->movie('Open Road')['id'];
        $this->assertSame('review', $this->movie('Open Road')['metadata_status']);

        $this->signIn($this->admin);
        $this->visit('admin/review')->assertSee('Open Road');
        $this->visit("admin/titles/{$title}/match?q=open+water")->assertSee('Open Water');
        $this->submit("admin/titles/{$title}/match", ['tmdb_id' => '21'])->assertRedirectTo(site_url("admin/titles/{$title}/match"));
        $this->work();

        $this->assertChosen(21, 'Open Water');
        $this->visit('admin/review')->assertDontSee("admin/titles/{$title}/");
        $this->assertSame(1, $this->db->table('audit_events')->where('event', 'catalog.corrected')->countAllResults());

        $this->rescan($library);
        $this->refresh();

        $this->assertChosen(21, 'Open Water');
        $file = $this->fileId('Open Road (1999).mkv');
        rename($this->media->path . '/root/films/Open Road (1999).mkv', $this->media->path . '/root/films/Renamed (2003).mkv');
        $this->rescan($library);

        $this->assertSame([$title], $this->titlesOf($file));
        $this->assertChosen(21, 'Open Water');
        // Not searched for again: only the chosen record is asked about.
        $this->assertSame('movie/21', $this->tmdb->api->paths[array_key_last($this->tmdb->api->paths)]);
    }

    public function testAReassignedFileStaysWhereItWasPut(): void
    {
        $this->film('Star Wars (1977).mkv', 'one');
        $this->film('Open Road (1999).mkv', 'two');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['search/movie'] = Fixtures::page(Fixtures::searchMovie(11, 'Star Wars', '1977-05-25'));
        $library = $this->films();
        $file    = $this->fileId('Open Road (1999).mkv');

        $this->signIn($this->admin);
        $this->visit("admin/files/{$file}")->assertSee('Open Road');
        $this->submit("admin/files/{$file}/movie", ['name' => 'Star Wars', 'year' => '1977', 'part' => '2']);
        $this->work();

        $star = (int) $this->movie('Star Wars')['id'];
        $this->assertSame([$star], $this->titlesOf($file));
        $this->assertSame('manual', $this->state($file));

        rename($this->media->path . '/root/films/Open Road (1999).mkv', $this->media->path . '/root/films/Something Else (2005).mkv');
        $this->rescan($library);
        $this->refresh();

        $this->assertSame([$star], $this->titlesOf($file));
        $this->assertSame('manual', $this->state($file));
        $this->assertSame(0, $this->db->table('titles')->where('recognized_name', 'Something Else')->countAllResults());
    }

    public function testAnIgnoredFileStaysOutUntilAskedBack(): void
    {
        $this->film('Star Wars (1977).mkv');
        $library = $this->films();
        $file    = $this->fileId('Star Wars (1977).mkv');

        $this->signIn($this->admin);
        $this->submit("admin/files/{$file}/ignore");
        $this->rescan($library);

        $this->assertSame([], $this->titlesOf($file));
        $this->assertSame('ignored', $this->state($file));
        $this->visit('admin/files')->assertSee('Star Wars (1977).mkv');
        $this->assertFileExists($this->media->path . '/root/films/Star Wars (1977).mkv');

        $this->submit("admin/files/{$file}/recognize");
        $this->work();

        $this->assertSame('matched', $this->state($file));
        $this->assertCount(1, $this->titlesOf($file));
    }

    public function testTypedTextSurvivesRescansRenamesAndRefresh(): void
    {
        $this->film('Star Wars (1977).mkv', 'the film');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $library = $this->films();
        $title   = (int) $this->movie('Star Wars')['id'];

        $this->signIn($this->admin);
        $this->submit("admin/titles/{$title}/edit", ['name' => 'A New Hope', 'overview' => "Mine.\r\nTwo lines."]);
        $this->rescan($library);
        $this->refresh();

        $movie = $this->movie('Star Wars');
        $this->assertSame('A New Hope', $movie['name']);
        $this->assertSame("Mine.\nTwo lines.", $movie['overview']);

        rename($this->media->path . '/root/films/Star Wars (1977).mkv', $this->media->path . '/root/films/Star Wars Redux (1978).mkv');
        $this->rescan($library);

        $this->assertSame('A New Hope', $this->movie('Star Wars Redux')['name']);
        $this->assertSame("Mine.\nTwo lines.", $this->movie('Star Wars Redux')['overview']);

        $this->submit("admin/titles/{$title}/automatic");

        $this->assertSame('Star Wars Redux', $this->movie('Star Wars Redux')['name']);
        $this->assertSame('[]', $this->movie('Star Wars Redux')['locked_fields']);
    }

    public function testATitleCanBeLeftWithoutARecord(): void
    {
        $this->film('Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $library = $this->films();
        $title   = (int) $this->movie('Star Wars')['id'];

        $this->signIn($this->admin);
        $this->submit("admin/titles/{$title}/no-record");
        $requests = $this->tmdb->api->paths;
        $this->rescan($library);
        $this->refresh();
        service('catalogMetadata')->retryUnmatched();
        $this->work();

        $movie = $this->movie('Star Wars');
        $this->assertSame('none', $movie['metadata_status']);
        $this->assertNull($movie['tmdb_id']);
        $this->assertNull($movie['overview']);
        $this->assertSame(0, $this->db->table('images')->countAllResults());
        $this->assertSame($requests, $this->tmdb->api->paths);

        $this->submit("admin/titles/{$title}/automatic");
        $this->work();

        $this->assertSame(11, (int) $this->movie('Star Wars')['tmdb_id']);
    }

    public function testTwoTitlesThatAreOneCanBeMerged(): void
    {
        $this->film('Star Wars (1977).mkv', 'one');
        $this->film('Krieg der Sterne (1977).mkv', 'two');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['search/movie'] = Fixtures::page(Fixtures::searchMovie(11, 'Star Wars', '1977-05-25'));
        $library = $this->films();
        $star    = (int) $this->movie('Star Wars')['id'];
        $other   = (int) $this->movie('Krieg der Sterne')['id'];
        $file    = $this->fileId('Krieg der Sterne (1977).mkv');

        $this->signIn($this->admin);
        $this->submit("admin/titles/{$other}/match", ['tmdb_id' => '11'])
            ->assertRedirectTo(site_url("admin/titles/{$other}/match?taken={$star}"));
        $this->visit("admin/titles/{$other}/match?taken={$star}")->assertSee('name="into" value="' . $star . '"');
        $this->submit("admin/titles/{$other}/merge", ['into' => (string) $star]);
        $this->rescan($library);

        $this->assertSame([$star], $this->titlesOf($file));
        $this->assertSame('manual', $this->state($file));
        $this->assertSame(0, service('reviewQueue')->count());
    }

    public function testEpisodeNumbersCanBeCorrected(): void
    {
        $path = 'tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv';
        $this->media->file('root/' . $path, 'episode');
        $library = $this->library('Shows', LibraryKind::Shows, 'tv');
        $file    = $this->fileId('Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv');

        $this->signIn($this->admin);
        $this->submit("admin/files/{$file}/episodes", ['name' => 'Game of Thrones', 'year' => '2011', 'season' => '2', 'episodes' => 'three'])
            ->assertSessionHas('error');
        $this->submit("admin/files/{$file}/episodes", ['name' => 'Game of Thrones', 'year' => '2011', 'season' => '2', 'episodes' => '3-4']);
        $this->rescan($library);

        $numbers = $this->db->query(
            'SELECT t.season_number, t.episode_number FROM ' . $this->db->prefixTable('title_files') . ' AS f
             JOIN ' . $this->db->prefixTable('titles') . ' AS t ON t.id = f.title_id
             WHERE f.media_file_id = ? ORDER BY t.episode_number',
            [$file],
        )->getResultArray();
        $this->assertSame([[2, 3], [2, 4]], array_map(static fn (array $r): array => array_map('intval', array_values($r)), $numbers));
        $this->assertSame(1, $this->db->table('titles')->where('kind', 'show')->countAllResults());
        $this->assertSame('manual', $this->state($file));
    }

    private function film(string $name, string $content = 'film'): void
    {
        $this->media->file('root/films/' . $name, $content);
    }

    private function films(): Library
    {
        return $this->library('Films', LibraryKind::Movies, 'films');
    }

    private function library(string $name, LibraryKind $kind, string $folder): Library
    {
        $library = service('libraries')->create($name, $kind, null, (int) $this->admin->id);
        service('libraries')->addFolder($library->id, 'main', $folder);
        $this->rescan($library, ScanKind::Incremental);

        return $library;
    }

    private function rescan(Library $library, ScanKind $kind = ScanKind::Full): void
    {
        $this->freshServices();
        service('libraryScanner')->scan($library->id, $kind);
        // Called directly: other tests take the scan's listeners away.
        service('catalogLinker')->linkLibrary($library->id);
        $this->work();
    }

    /** Lets everything grow old enough to be fetched again, and has it done. */
    private function refresh(): void
    {
        $table = $this->db->prefixTable('titles');
        $this->db->query("UPDATE {$table} SET metadata_fetched_at = datetime(metadata_fetched_at, '-160 days'),
                          metadata_attempted_at = datetime(metadata_attempted_at, '-160 days')");
        service('jobQueue')->push(ScheduleMetadataJob::TYPE);
        $this->work();
    }

    private function work(): void
    {
        $this->freshServices();
        $worker = new Worker(service('jobQueue'), config(Jobs::class), $this->db);

        while ($worker->runNext(['default'], static fn (): bool => false) !== null) {
            // Until nothing is due.
        }
    }

    private function signIn(User $account): void
    {
        $this->actingAs($account);
        $profile = $this->db->table('profiles')->where('user_id', $account->id)->get()->getRowArray();
        $this->submit('profiles/' . $profile['id'] . '/select');
    }

    private function assertChosen(int $record, string $name): void
    {
        $movie = $this->movie('Open Road');
        $this->assertSame($record, (int) $movie['tmdb_id']);
        $this->assertSame($name, $movie['name']);
        $this->assertSame('matched', $movie['metadata_status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function movie(string $recognized): array
    {
        $row = $this->db->table('titles')->where(['kind' => 'movie', 'recognized_name' => $recognized])->get()->getRowArray();
        $this->assertNotNull($row, "No movie recognized as {$recognized}.");

        return $row;
    }

    private function fileId(string $path): int
    {
        $row = $this->db->table('media_files')->where('relative_path', $path)->get()->getRowArray();
        $this->assertNotNull($row, "No file {$path}.");

        return (int) $row['id'];
    }

    private function state(int $file): string
    {
        return $this->db->table('media_files')->where('id', $file)->get()->getRowArray()['match_status'];
    }

    /**
     * @return list<int>
     */
    private function titlesOf(int $file): array
    {
        $rows = $this->db->table('title_files')->where('media_file_id', $file)->orderBy('title_id')->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['title_id'], $rows);
    }
}
