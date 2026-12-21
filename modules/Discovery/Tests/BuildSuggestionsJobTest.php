<?php

declare(strict_types=1);

namespace Modules\Discovery\Tests;

use CodeIgniter\I18n\Time;
use Modules\Activity\Services\TitleMark;
use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Discovery\Jobs\BuildSuggestionsJob;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Jobs\FetchCandidateJob;
use Modules\Metadata\Tests\Support\FakeTmdb;

/**
 * When suggestions are built, and how many TMDB lookups a profile's builds may ask for
 * (docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md §9).
 *
 * @internal
 */
final class BuildSuggestionsJobTest extends BrowseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sets a token and answers in place of TMDB until tearDown().
        new FakeTmdb($this->media->path . '/cache');
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();

        parent::tearDown();
    }

    private function profile(): int
    {
        return $this->profiles[(int) $this->ana->id]->id;
    }

    /** @return list<array<string, mixed>> */
    private function jobs(string $type): array
    {
        return $this->db->table('jobs')->where('type', $type)->where('status', 'queued')->get()->getResultArray();
    }

    private function known(int $tmdbId): void
    {
        service('metadataRepository')->saveCandidates(
            [new CandidateRecord(TitleKind::Movie, $tmdbId, 'Record ' . $tmdbId, '2003-05-15', null, null, [28], 7.0, 1000, 'en')],
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
    }

    public function testAMarkQueuesOneBuildAMinuteLater(): void
    {
        service('tasteMarks')->markTitle($this->profile(), 'movie', 603, TitleMark::Like);
        service('tasteMarks')->markTitle($this->profile(), 'movie', 604, TitleMark::Hidden);

        $jobs = $this->jobs(BuildSuggestionsJob::TYPE);
        $this->assertCount(1, $jobs);
        $this->assertSame(['profile_id' => $this->profile()], json_decode($jobs[0]['payload'], true));
        $this->assertSame(60, strtotime($jobs[0]['available_at']) - strtotime($jobs[0]['created_at']));
    }

    public function testTheBuildQueuesLookupsWithinTheCap(): void
    {
        for ($id = 1000; $id < 1250; $id++) {
            $this->known($id);
            service('tasteMarks')->want($this->profile(), 'movie', $id);
        }

        $this->assertNotNull(service('suggestionRuns')->run($this->profile()), 'It goes on later.');
        $this->assertCount(200, $this->jobs(FetchCandidateJob::TYPE));

        // Nothing more today.
        $this->assertNull(service('suggestionRuns')->run($this->profile()));
        $this->assertCount(200, $this->jobs(FetchCandidateJob::TYPE));

        // Tomorrow the rest; those still queued are not asked for twice.
        Time::setTestNow(Time::now('UTC')->addDays(1));
        service('suggestionRuns')->run($this->profile());
        $this->assertCount(250, $this->jobs(FetchCandidateJob::TYPE));
    }

    public function testWithoutATokenNothingIsQueuedOrBuilt(): void
    {
        FakeTmdb::reset();
        $this->known(1000);
        service('tasteMarks')->want($this->profile(), 'movie', 1000);

        $this->assertNull(service('suggestionRuns')->run($this->profile()));

        $this->assertFalse(service('suggestions')->hasList($this->profile()));
        $this->assertSame([], $this->jobs(FetchCandidateJob::TYPE));
    }

    public function testNothingIsBuiltOrLookedUpForAMemberWithAnAgeLimit(): void
    {
        $this->known(1000);
        service('tasteMarks')->want($this->profile(), 'movie', 1000);
        $this->db->table('account_access')->where('user_id', (int) $this->ana->id)->update(['max_age' => 12, 'allow_unrated' => 0]);

        $this->assertNull(service('suggestionRuns')->run($this->profile()));

        $this->assertFalse(service('suggestions')->hasList($this->profile()));
        $this->assertSame([], $this->jobs(FetchCandidateJob::TYPE));
    }

    public function testAWantedTitleThatArrivedLeavesTheList(): void
    {
        $this->known(604);
        service('tasteMarks')->want($this->profile(), 'movie', 604);
        service('tasteMarks')->want($this->profile(), 'movie', 605);
        $movie = $this->movie('Reloaded');
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => 604]);

        service('suggestionRuns')->run($this->profile());

        $this->assertSame([605], array_column(service('tasteMarks')->wanted($this->profile()), 'tmdbId'));
    }

    public function testTheDailyScheduleBuildsOnlyActiveProfiles(): void
    {
        $bob = $this->profiles[(int) $this->bob->id]->id;
        service('tasteMarks')->markTitle($this->profile(), 'movie', 603, TitleMark::Like);
        service('tasteMarks')->markTitle($bob, 'movie', 603, TitleMark::Like);
        $this->db->table('title_marks')->where('profile_id', $this->profile())->update(['updated_at' => Time::now('UTC')->subDays(10)->format('Y-m-d H:i:s.uP')]);
        $this->db->table('title_marks')->where('profile_id', $bob)->update(['updated_at' => Time::now('UTC')->subDays(40)->format('Y-m-d H:i:s.uP')]);
        $this->db->table('jobs')->where('type', BuildSuggestionsJob::TYPE)->delete();

        service('suggestionRuns')->scheduleActive();

        $this->assertSame([$this->profile()], array_map(static fn (array $job): int => json_decode($job['payload'], true)['profile_id'], $this->jobs(BuildSuggestionsJob::TYPE)));
    }

    public function testAWantedTitleWhoseRecordExpiredIsLookedUpAgain(): void
    {
        $this->known(604);
        service('tasteMarks')->want($this->profile(), 'movie', 604);
        // The tidy-up deleted what TMDB said (MET-04).
        $this->db->table('tmdb_candidates')->where('tmdb_id', 604)->delete();

        service('suggestionRuns')->run($this->profile());

        $this->assertSame(['{"kind":"movie","tmdb_id":604}'], array_column($this->jobs(FetchCandidateJob::TYPE), 'payload'));
    }

    public function testAMarkMadeWhileTheBuildRunsBuildsAgainSoon(): void
    {
        $this->known(604);
        $marked = false;
        // Another request marks a title while the build writes its list.
        $other = function ($query) use (&$marked): void {
            if (! $marked && preg_match('/^\s*DELETE FROM\s+\S*suggestions\b/i', (string) $query) === 1) {
                $marked = true;
                Time::setTestNow(Time::now('UTC')->addSeconds(1));
                service('tasteMarks')->markTitle($this->profile(), 'movie', 604, TitleMark::Like);
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery', $other);

        try {
            $again = service('suggestionRuns')->run($this->profile());
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $other);
        }

        $this->assertTrue($marked);
        $this->assertSame(60, $again);
    }

    public function testNothingChangedMeansNoRebuild(): void
    {
        service('tasteMarks')->markTitle($this->profile(), 'movie', 604, TitleMark::Hidden);

        $this->assertNull(service('suggestionRuns')->run($this->profile()));
    }

    public function testAPageWithoutAListQueuesABuildAtOnce(): void
    {
        service('suggestionRuns')->requestBuild($this->profile());

        $jobs = $this->jobs(BuildSuggestionsJob::TYPE);
        $this->assertCount(1, $jobs);
        $this->assertSame(0, strtotime($jobs[0]['available_at']) - strtotime($jobs[0]['created_at']));
    }
}
