<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests;

use Config\Pms;
use Config\Services;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Playback\Jobs\ConvertSubtitleJob;
use Modules\Subtitles\Config\Subtitles;
use Modules\Subtitles\Jobs\DownloadSubtitleJob;
use Modules\Subtitles\Jobs\SearchSubtitlesJob;
use Modules\Subtitles\Providers\ProviderFile;
use Modules\Subtitles\Providers\ProviderRegistry;
use Modules\Subtitles\Providers\SubtitleCandidate;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Modules\Subtitles\Tests\Support\FakeProvider;

/**
 * Subtitle search through the real endpoints, jobs, converter and delivery; only
 * the provider is a fake (its parsing is in SubdlProviderTest).
 *
 * @internal
 */
final class SubtitleSearchApiTest extends ActivityTestCase
{
    private FakeProvider $provider;
    private string $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->media->path . '/subtitles';
        $pms         = config(Pms::class);

        $pms->subtitlesPath = $this->store;
        $this->provider     = new FakeProvider([new SubtitleCandidate('subdl', '/subtitle/1-2.zip', 'ro', 'Ember.S01E02.720p', false, 1, 2)]);
        Services::injectMock('subtitleProviders', new ProviderRegistry($this->provider));
        // An address of a rate limit that a test run must not meet by accident.
        config(Subtitles::class)->searchesPerHour  = 60;
        config(Subtitles::class)->downloadsPerHour = 30;
    }

    protected function tearDown(): void
    {
        Services::resetSingle('subtitleProviders');

        parent::tearDown();
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['subtitleSearch', 'subtitleSearchRepository', 'subtitleStore'] as $name) {
            Services::resetSingle($name);
        }
    }

    public function testOnlyAProfileThatMayPlayTheFileCanSearchOrFollowADownload(): void
    {
        $movie = $this->movie('Ember');

        $this->api('GET', $this->url($movie['file']))->assertStatus(401);

        // An account with no profile selected.
        $this->actingAs($this->ana);
        $this->api('GET', $this->url($movie['file']))->assertStatus(403);

        // Another account's file looks like no file at all.
        $this->language($this->bob, 'ro');
        $this->watchAs($this->bob);
        $this->assertProblem($this->api('GET', $this->url($movie['file'])), 404, 'not_found');
        $this->assertProblem($this->api('POST', $this->url($movie['file']), []), 404, 'not_found');
        $this->assertSame([], $this->provider->searches);

        // Nor can a download of someone else's file be followed.
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);
        $this->search($movie['file']);
        $this->runJobs();
        $id = $this->json($this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", ['result' => $this->resultId($movie['file'])]))['id'];
        $this->watchAs($this->bob);
        $this->assertProblem($this->api('GET', "api/v1/subtitle-downloads/{$id}"), 404, 'not_found');
        $this->assertProblem($this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", ['result' => 'x']), 404, 'not_found');
    }

    public function testAProfileWithoutALanguageAndAServerWithoutAKeyAreToldSo(): void
    {
        $movie = $this->movie('Ember');
        $this->watchAs($this->ana);

        $this->assertProblem($this->api('GET', $this->url($movie['file'])), 422, 'language_required');

        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);
        $this->assertProblem($this->api('GET', $this->url($movie['file']) . '?language=xx'), 422, 'language_unsupported');

        $this->provider->configured = false;
        $state                      = $this->json($this->api('GET', $this->url($movie['file'])));
        $this->assertFalse($state['configured']);
        $this->assertProblem($this->api('POST', $this->url($movie['file']), []), 422, 'not_configured');
        $this->assertSame([], $this->provider->searches);
    }

    public function testAMovieIsSearchedForByAJobAndTheResultsAreCached(): void
    {
        $movie = $this->movie('Ember');
        $this->db->table('titles')->where('id', $movie['id'])->update(['tmdb_id' => 4242]);
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);

        $state = $this->json($this->api('GET', $this->url($movie['file'])));
        $this->assertSame(['ro', true, 'idle', false], [$state['language'], $state['configured'], $state['status'], $state['has_subtitle']]);

        $response = $this->api('POST', $this->url($movie['file']), []);
        $response->assertStatus(202);
        $this->assertSame('pending', $this->json($response)['status']);
        // Asking again while it is looked for adds nothing.
        $this->api('POST', $this->url($movie['file']), [])->assertStatus(202);
        $this->assertSame(1, $this->db->table('jobs')->where('type', SearchSubtitlesJob::TYPE)->countAllResults());
        // The web request itself never talked to the provider.
        $this->assertSame([], $this->provider->searches);

        $this->runJobs();

        $query = $this->provider->searches[0];
        $this->assertSame(['Ember', 2001, null, null, 4242, 'ro', 'Ember.mp4'], [$query->title, $query->year, $query->season, $query->episode, $query->tmdbId, $query->language, $query->fileName]);

        $ready = $this->json($this->api('GET', $this->url($movie['file'])));
        $this->assertSame('ready', $ready['status']);
        $this->assertSame('Ember.S01E02.720p', $ready['results'][0]['release']);
        $this->assertArrayNotHasKey('reference', $ready['results'][0]);

        // Used again without another request.
        $this->assertSame(200, $this->api('POST', $this->url($movie['file']), [])->response()->getStatusCode());
        $this->assertSame(1, count($this->provider->searches));
    }

    public function testAnEpisodeIsSearchedForByShowSeasonAndEpisode(): void
    {
        $show = $this->show('Ember', ['2x5']);
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);

        $this->search($show['files']['2x5']);
        $this->runJobs();

        $query = $this->provider->searches[0];
        $this->assertSame(['Ember', 2, 5], [$query->title, $query->season, $query->episode]);
    }

    public function testAFileAlreadyHavingTheLanguageSaysSo(): void
    {
        $movie = $this->movie('Ember');
        $this->subtitle($movie['file'], ['relative_path' => 'Ember.ron.srt', 'language' => 'ron']);
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);

        $this->assertTrue($this->json($this->api('GET', $this->url($movie['file'])))['has_subtitle']);
        // Another language is not covered by it.
        $this->assertFalse($this->json($this->api('GET', $this->url($movie['file']) . '?language=fr'))['has_subtitle']);
    }

    public function testAFailedSearchIsRememberedUntilAPersonAsksAgain(): void
    {
        $movie                 = $this->movie('Ember');
        $this->provider->failWith = SubtitleProviderException::UNAVAILABLE;
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);

        $this->search($movie['file']);
        $this->runJobs();

        $failed = $this->json($this->api('GET', $this->url($movie['file'])));
        $this->assertSame(['failed', 'unavailable'], [$failed['status'], $failed['error']]);

        // A page opening again does not hit a failing service again ...
        $this->api('POST', $this->url($movie['file']), [])->assertStatus(200);
        $this->assertCount(1, $this->provider->searches);

        // ... a click on "Try again" does.
        $this->provider->failWith = null;
        $this->api('POST', $this->url($movie['file']), ['retry' => true])->assertStatus(202);
        $this->runJobs();
        $this->assertSame('ready', $this->json($this->api('GET', $this->url($movie['file'])))['status']);
    }

    public function testTheServerLimitsHowOftenItAsksTheProvider(): void
    {
        $movie = $this->movie('Ember');
        config(Subtitles::class)->searchesPerHour = 1;
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);

        $this->search($movie['file']);
        $this->assertProblem($this->api('POST', $this->url($movie['file']) . '', ['language' => 'fr']), 429, 'rate_limited');
    }

    public function testTheChosenSubtitleIsDownloadedConvertedAndDeliveredToThePlayer(): void
    {
        $movie = $this->movie('Ember');
        // What a site gives: a legacy code page, which the profile's language tells apart.
        $srt = iconv('UTF-8', 'CP1250', "1\n00:00:01,000 --> 00:00:02,000\nBăiatul în pădure\n");
        $this->provider->file = new ProviderFile('Ember.srt', $srt);
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);
        $this->search($movie['file']);
        $this->runJobs();

        $this->assertProblem($this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", ['result' => 'nonsense']), 404, 'unknown_result');

        $response = $this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", ['result' => $this->resultId($movie['file'])]);
        $response->assertStatus(202);
        $download = $this->json($response);
        $this->assertSame('queued', $download['status']);
        // The same choice again is the same download.
        $this->assertSame($download['id'], $this->json($this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", ['result' => $this->resultId($movie['file'])]))['id']);

        $this->runJobs();

        $done = $this->json($this->api('GET', "api/v1/subtitle-downloads/{$download['id']}"));
        $this->assertSame('ready', $done['status']);
        $this->assertSame(['ro', 'srt'], [$done['subtitle']['language'], $done['subtitle']['format']]);

        $row = $this->db->table('subtitles')->where('id', $done['subtitle']['id'])->get()->getRowArray();
        $this->assertSame(['downloaded', 'ready'], [$row['source'], $row['cache_status']]);
        $this->assertFileExists($this->store . '/' . $row['relative_path']);
        // Nothing was written under the media root, and the video is as it was.
        $this->assertSame([], glob($this->root . '/ana/films/*.srt'));
        $this->assertSame('content of Ember.mp4', file_get_contents($this->root . '/ana/films/Ember.mp4'));

        // The open session can deliver it: the track list of a new session holds it ...
        $session = $this->started($movie['file']);
        $track   = array_values(array_filter($session['subtitles'], static fn (array $t): bool => $t['id'] === $done['subtitle']['id']))[0];
        $this->assertNotNull($track['url']);
        $served = $this->assertServed($track['url']);
        $served->assertHeader('X-Accel-Redirect', '/_cache/' . $row['cache_name']);
        // ... as UTF-8 WebVTT.
        $this->assertStringContainsString('Băiatul în pădure', (string) file_get_contents($this->cache . '/' . $row['cache_name']));

        // The file now has a Romanian subtitle: nothing to look for by itself.
        $this->assertTrue($this->json($this->api('GET', $this->url($movie['file'])))['has_subtitle']);
    }

    public function testADownloadWhoseJobIsGoneIsReportedAsFailed(): void
    {
        $movie = $this->movie('Ember');
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);
        $this->search($movie['file']);
        $this->runJobs();
        $request = ['result' => $this->resultId($movie['file'])];
        $id      = $this->json($this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", $request))['id'];

        // The worker died: the queue gave the job up without the handler saying anything.
        $queue = service('jobQueue');
        $queue->fail($queue->reserve(['interactive']), 'The worker stopped responding.', true);

        $status = $this->json($this->api('GET', "api/v1/subtitle-downloads/{$id}"));
        $this->assertSame(['failed', 'interrupted'], [$status['status'], $status['error']]);
        // Asking again starts a new download.
        $again = $this->json($this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", $request));
        $this->assertSame('queued', $again['status']);
        $this->assertNotSame($id, $again['id']);
    }

    public function testAnUnexpectedErrorMarksTheDownloadFailed(): void
    {
        $movie = $this->movie('Ember');
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);
        $this->search($movie['file']);
        $this->runJobs();
        $id = $this->json($this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", ['result' => $this->resultId($movie['file'])]))['id'];
        $this->provider->crash = new \RuntimeException('The disk is full.');

        try {
            $this->runJobs();
            $this->fail('The job itself must still fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The disk is full.', $e->getMessage());
        }

        $row = $this->db->table('subtitle_downloads')->where('id', $id)->get()->getRowArray();
        $this->assertSame(['failed', 'interrupted'], [$row['status'], $row['error_code']]);
    }

    public function testWhatCannotBeReadIsRefusedAndLeavesNothingBehind(): void
    {
        $movie = $this->movie('Ember');
        $this->language($this->ana, 'ro');
        $this->watchAs($this->ana);
        $this->search($movie['file']);
        $this->runJobs();
        $result = $this->resultId($movie['file']);

        foreach (
            [
            ['text without cues', new ProviderFile('a.srt', "this is not a subtitle\n"), 'invalid_subtitle'],
            ['a program', new ProviderFile('a.php', '<?php echo 1;'), 'no_subtitle_file'],
            ] as [$why, $file, $error]
        ) {
            $this->provider->file = $file;
            $id                   = $this->json($this->api('POST', "api/v1/files/{$movie['file']}/subtitle-downloads", ['result' => $result]))['id'];
            $this->runJobs();

            $status = $this->json($this->api('GET', "api/v1/subtitle-downloads/{$id}"));
            $this->assertSame(['failed', $error, null], [$status['status'], $status['error'], $status['subtitle']], $why);
            $this->assertSame(0, $this->db->table('subtitles')->where('source', 'downloaded')->countAllResults(), $why);
            $this->assertSame([], glob($this->store . '/*/*'), $why);
        }
    }

    public function testTheProfileLanguageIsSetOnTheProfile(): void
    {
        $profile = $this->profiles[(int) $this->ana->id];
        $this->watchAs($this->ana);

        $saved = $this->api('PATCH', 'api/v1/profiles/' . $profile->id, ['preferred_subtitle_lang' => 'pt-BR']);
        $saved->assertStatus(200);
        $this->assertSame('pt-BR', $this->json($saved)['preferred_subtitle_lang']);

        $this->assertProblem($this->api('PATCH', 'api/v1/profiles/' . $profile->id, ['preferred_subtitle_lang' => 'klingon']), 422, 'validation_failed');
        $this->assertSame('pt-BR', $this->db->table('profiles')->where('id', $profile->id)->get()->getRow()->preferred_subtitle_lang);

        $this->assertSame('pt-BR', $this->json($this->api('PATCH', 'api/v1/profiles/' . $profile->id, ['preferred_subtitle_lang' => 'pt-BR']))['preferred_subtitle_lang']);
        $cleared = $this->json($this->api('PATCH', 'api/v1/profiles/' . $profile->id, ['preferred_subtitle_lang' => '']));
        $this->assertNull($cleared['preferred_subtitle_lang']);
    }

    // ---- helpers ----

    private function url(int $file): string
    {
        return "api/v1/files/{$file}/subtitle-search";
    }

    private function language(\CodeIgniter\Shield\Entities\User $account, string $language): void
    {
        $this->db->table('profiles')->where('id', $this->profiles[(int) $account->id]->id)->update(['preferred_subtitle_lang' => $language]);
    }

    private function search(int $file): void
    {
        $this->api('POST', $this->url($file), [])->assertStatus(202);
    }

    private function resultId(int $file): string
    {
        return $this->json($this->api('GET', $this->url($file)))['results'][0]['id'];
    }

    /** What the worker does until the queue is empty. */
    private function runJobs(): void
    {
        $queue = service('jobQueue');

        while (($job = $queue->reserve(['interactive'])) !== null) {
            $handler = match ($job->type) {
                SearchSubtitlesJob::TYPE  => new SearchSubtitlesJob(),
                DownloadSubtitleJob::TYPE => new DownloadSubtitleJob(),
                ConvertSubtitleJob::TYPE  => new ConvertSubtitleJob(),
                default                   => throw new \LogicException('Unexpected job ' . $job->type),
            };

            try {
                $handler->handle($job->payload, new JobContext($queue, $job, 60, static fn (): bool => false));
                $queue->complete($job);
            } catch (PermanentJobFailure $e) {
                $queue->fail($job, $e->getMessage(), true);
            }
        }
    }
}
