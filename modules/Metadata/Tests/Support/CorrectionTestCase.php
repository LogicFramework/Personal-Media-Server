<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests\Support;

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

/**
 * A films and a shows folder below one media root, a faked TMDB, an
 * administrator and a member, for tests of corrections (REC-06).
 */
abstract class CorrectionTestCase extends IdentityTestCase
{
    protected TemporaryDirectory $media;
    protected FakeTmdb $tmdb;
    protected User $admin;
    protected User $member;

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
            'titleCorrections', 'fileCorrections', 'fileMatching', 'libraryScanner', 'reviewQueue', 'catalogMetadata', 'titleReview',
        ];

        foreach ($names as $name) {
            Services::resetSingle($name);
        }
    }

    protected function film(string $name, string $content = 'film'): void
    {
        $this->media->file('root/films/' . $name, $content);
    }

    protected function films(): Library
    {
        return $this->library('Films', LibraryKind::Movies, 'films');
    }

    protected function library(string $name, LibraryKind $kind, string $folder): Library
    {
        $library = service('libraries')->create($name, $kind, null, (int) $this->admin->id);
        service('libraries')->addFolder($library->id, 'main', $folder);
        $this->rescan($library, ScanKind::Incremental);

        return $library;
    }

    protected function rescan(Library $library, ScanKind $kind = ScanKind::Full): void
    {
        $this->freshServices();
        service('libraryScanner')->scan($library->id, $kind);
        // Called directly: other tests take the scan's listeners away.
        service('catalogLinker')->linkLibrary($library->id);
        $this->work();
    }

    /** Lets everything grow old enough to be fetched again, and has it done. */
    protected function refresh(): void
    {
        $table = $this->db->prefixTable('titles');
        $this->db->query("UPDATE {$table} SET metadata_fetched_at = datetime(metadata_fetched_at, '-160 days'),
                          metadata_attempted_at = datetime(metadata_attempted_at, '-160 days')");
        service('jobQueue')->push(ScheduleMetadataJob::TYPE);
        $this->work();
    }

    protected function work(): void
    {
        $this->freshServices();
        $worker = new Worker(service('jobQueue'), config(Jobs::class), $this->db);

        while ($worker->runNext(['default'], static fn (): bool => false) !== null) {
            // Until nothing is due.
        }
    }

    protected function signIn(User $account): void
    {
        $this->actingAs($account);
        $profile = $this->db->table('profiles')->where('user_id', $account->id)->get()->getRowArray();
        $this->submit('profiles/' . $profile['id'] . '/select');
    }

    protected function assertChosen(int $record, string $name): void
    {
        $movie = $this->movie('Open Road');
        $this->assertSame($record, (int) $movie['tmdb_id']);
        $this->assertSame($name, $movie['name']);
        $this->assertSame('matched', $movie['metadata_status']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function movie(string $recognized): array
    {
        $row = $this->db->table('titles')->where(['kind' => 'movie', 'recognized_name' => $recognized])->get()->getRowArray();
        $this->assertNotNull($row, "No movie recognized as {$recognized}.");

        return $row;
    }

    protected function fileId(string $path): int
    {
        $row = $this->db->table('media_files')->where('relative_path', $path)->get()->getRowArray();
        $this->assertNotNull($row, "No file {$path}.");

        return (int) $row['id'];
    }

    protected function state(int $file): string
    {
        return $this->db->table('media_files')->where('id', $file)->get()->getRowArray()['match_status'];
    }

    /**
     * @return list<int>
     */
    protected function titlesOf(int $file): array
    {
        $rows = $this->db->table('title_files')->where('media_file_id', $file)->orderBy('title_id')->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['title_id'], $rows);
    }
}
