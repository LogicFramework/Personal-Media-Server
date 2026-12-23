<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use Config\Pms;
use Config\Services;
use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\Scheduler;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Services\Artwork\CandidatePosters;
use Modules\Metadata\Services\Artwork\ImageDownloader;
use Modules\Metadata\Tests\Support\FakeTmdb;

/**
 * Viewing in the public demo starts no work: no job is queued by a page or by the schedule
 * beyond what stays on the machine, nothing is asked of TMDB, and no row is changed. TMDB is
 * set up here, so that only demo mode can be what holds it back.
 *
 * @internal
 */
final class DemoBackgroundTest extends ApiTestCase
{
    private bool $demoBefore = false;

    private ?FakeTmdb $tmdb = null;

    private string $posters = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->demoBefore = config(Pms::class)->demo;
        $this->tmdb       = new FakeTmdb($this->cache);
        $this->posters    = $this->cache . '/posters';
        mkdir($this->posters);
        config(Pms::class)->demo = true;
    }

    protected function tearDown(): void
    {
        config(Pms::class)->demo = $this->demoBefore;
        FakeTmdb::reset();

        parent::tearDown();
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('personPages');

        // Covers come from the pretend image server and are kept in a folder of this test.
        if ($this->tmdb !== null) {
            Services::injectMock('candidatePosters', new CandidatePosters(
                new ImageDownloader($this->tmdb->pictures, config(Metadata::class)),
                config(Metadata::class),
                $this->posters,
            ));
        }
    }

    public function testTheScheduleQueuesOnlyWorkThatStaysOnTheMachine(): void
    {
        $this->db->table('jobs')->truncate();

        $enqueued = (new Scheduler($this->db, service('jobQueue'), config(Jobs::class)))->enqueueDue();

        $this->assertEqualsCanonicalizing(['prune-playback-sessions', 'make-thumbnails', 'find-markers', 'file-checks'], $enqueued);
        $this->assertEqualsCanonicalizing(
            ['prune_playback_sessions', 'make_thumbnails', 'find_markers', 'file_check'],
            array_column($this->db->table('jobs')->get()->getResultArray(), 'type'),
        );
    }

    public function testHomeSuggestionsAndAPersonPageQueueNothing(): void
    {
        $person = $this->credited();
        $this->db->table('jobs')->truncate();
        $this->watchAs($this->ana);

        // Without a list of suggestions, Home and Discover would ask for a first build.
        $this->page('/');
        $this->page('suggestions');
        $page = $this->page("people/{$person}");
        $this->json($this->bearer($this->device($this->ana), 'GET', "api/v1/people/{$person}"));

        $this->assertStringNotContainsString(lang('Browse.person.pending'), $page);
        $this->assertSame([], array_column($this->db->table('jobs')->get()->getResultArray(), 'type'));
    }

    public function testASuggestionBuildAsksForNoLookup(): void
    {
        $person = $this->credited();
        $tmdbId = (int) $this->db->table('people')->where('id', $person)->get()->getRow()->tmdb_id;
        $this->db->table('jobs')->truncate();

        $this->assertFalse(service('personLookup')->requestInBackground($tmdbId));
        service('suggestionRuns')->requestBuild($this->profiles[(int) $this->ana->id]->id);
        $this->assertSame(0, $this->db->table('jobs')->countAllResults());
    }

    public function testACoverOfAPersonIsServedOnlyFromTheCache(): void
    {
        $person = $this->credited();
        $this->watchAs($this->ana);

        $this->assertOnlyFromTheCache("people/{$person}/poster/far.jpg", 'far.jpg');
    }

    public function testACoverOfASuggestionIsServedOnlyFromTheCache(): void
    {
        $movie = $this->movie('The Matrix');
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => 603]);
        $this->db->table('title_recommendations')->insert(['title_id' => $movie['id'], 'tmdb_id' => 604, 'position' => 0]);
        service('metadataRepository')->saveCandidates(
            [new CandidateRecord(TitleKind::Movie, 604, 'The Matrix Reloaded', '2003-05-15', '/p604.jpg', 'More of it.', [28], 7.1, 12694, 'en')],
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
        $profile = $this->profiles[(int) $this->ana->id]->id;
        service('watchProgress')->markWatched($this->actorOf($this->ana), $profile, $movie['id']);
        service('suggestionBuilder')->build($this->actorOf($this->ana), $profile);
        $this->watchAs($this->ana);

        $this->assertOnlyFromTheCache('suggestions/cover/movie/604/p604.jpg', 'p604.jpg');
    }

    public function testACoverOfTheCorrectionPageIsServedOnlyFromTheCache(): void
    {
        $this->watchAs($this->admin);

        $this->assertOnlyFromTheCache('admin/tmdb-poster/abc123.jpg', 'abc123.jpg');
    }

    public function testTheImportPagesChangeNothing(): void
    {
        $this->db->table('watch_imports')->insert([
            'source'     => 'jellyfin',
            'host'       => 'media.example.test',
            'secret'     => 'sealed',
            'status'     => 'previewed',
            'created_by' => (int) $this->admin->id,
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
            'expires_at' => '2026-12-01 11:00:00',
        ]);
        $before = $this->db->table('watch_imports')->get()->getResultArray();
        $this->watchAs($this->admin);

        $this->page('admin/import');
        $this->page('admin/import/' . $before[0]['id']);

        $this->assertSame($before, $this->db->table('watch_imports')->get()->getResultArray());
    }

    /** A person of a title Ana may see, never asked about, whose filmography names one cover. */
    private function credited(): int
    {
        $movie = $this->movie('Amber');
        $this->actor($movie['id'], 'Ana Pop');
        $this->db->table('people')->where('name', 'Ana Pop')->update(['filmography' => json_encode([
            ['kind' => 'movie', 'id' => 900, 'name' => 'Far Film', 'year' => 2021, 'role' => 'actor', 'character' => null, 'poster' => '/far.jpg', 'episodes' => null],
        ], JSON_THROW_ON_ERROR)]);

        return (int) $this->db->table('people')->where('name', 'Ana Pop')->get()->getRow()->id;
    }

    private function assertOnlyFromTheCache(string $path, string $file): void
    {
        // TMDB has it, and would give it if it were asked.
        $this->tmdb->picture('w185/' . $file);

        $this->assertNotFound($path);
        $this->assertSame([], $this->tmdb->pictures->paths);

        file_put_contents($this->posters . '/' . $file, 'cover-bytes');

        $this->assertSame('cover-bytes', $this->page($path));
        $this->assertSame([], $this->tmdb->pictures->paths);
    }
}
