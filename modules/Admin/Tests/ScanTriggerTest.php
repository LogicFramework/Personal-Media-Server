<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Test\TestResponse;
use Modules\Admin\Services\ScanTrigger;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\Library;

/**
 * The scan trigger for Sonarr, Radarr and scripts (ADM-08): the key, how it may be sent, the limit
 * on wrong keys, and which libraries a call scans.
 *
 * @internal
 */
final class ScanTriggerTest extends AdminTestCase
{
    private const ROUTE = 'api/v1/integrations/scan';

    private Library $shows;
    private Library $mixed;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['tv', 'all'] as $folder) {
            mkdir($this->root . '/' . $folder);
        }

        $this->shows = service('libraries')->create('Shows', LibraryKind::Shows);
        service('libraries')->addFolder($this->shows->id, 'main', 'tv');
        $this->mixed = service('libraries')->create('Everything', LibraryKind::Mixed);
        service('libraries')->addFolder($this->mixed->id, 'main', 'all');
    }

    private function key(): string
    {
        return service('integrationKey')->create((int) $this->admin->id, '127.0.0.1');
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function trigger(array $body, array $headers, string $path = self::ROUTE): TestResponse
    {
        return $this->api('POST', $path, $body, $headers);
    }

    /** @return list<int> libraries with a queued scan */
    private function queued(): array
    {
        $ids = array_map(
            static fn (array $row): int => (int) json_decode((string) $row['payload'], true)['library_id'],
            $this->db->table('jobs')->where('type', 'scan_library')->where('status', 'queued')->get()->getResultArray(),
        );
        sort($ids);

        return $ids;
    }

    public function testWithoutAKeyNothingIsScanned(): void
    {
        $this->assertProblem($this->trigger(['path' => $this->root . '/tv'], []), 401, 'unauthenticated');

        // Before any key exists, nothing matches, not even an empty one.
        $this->assertProblem($this->trigger(['path' => $this->root . '/tv'], ['X-Api-Key' => '']), 401, 'unauthenticated');
        $this->assertSame([], $this->queued());
    }

    public function testAWrongKeyIsRefusedAndTheRightOneScans(): void
    {
        $key = $this->key();

        $this->assertProblem($this->trigger(['path' => $this->root . '/tv'], ['X-Api-Key' => $key . 'x']), 401, 'unauthenticated');
        $this->assertSame([], $this->queued());

        $response = $this->trigger(['path' => $this->root . '/tv/Show (2020)/Season 01'], ['X-Api-Key' => $key]);

        $response->assertStatus(202);
        $this->assertSame(['test' => false, 'libraries' => [$this->shows->id]], $this->json($response));
        $this->assertSame([$this->shows->id], $this->queued());
    }

    public function testTheKeyMayBeThePasswordOfBasicAuthentication(): void
    {
        $key = $this->key();

        $this->trigger(['path' => $this->root . '/all'], ['Authorization' => 'Basic ' . base64_encode('sonarr:' . $key)])->assertStatus(202);
        $this->assertSame([$this->mixed->id], $this->queued());

        $this->assertProblem($this->trigger([], ['Authorization' => 'Basic ' . base64_encode($key . ':wrong')]), 401, 'unauthenticated');
        $this->assertProblem($this->trigger([], ['Authorization' => 'Bearer ' . $key]), 401, 'unauthenticated');
    }

    public function testAKeyInTheAddressIsRefusedEvenWhenItIsRight(): void
    {
        $key = $this->key();

        foreach (['apikey', 'api_key', 'key'] as $name) {
            $this->assertProblem($this->trigger(['path' => $this->root . '/tv'], [], self::ROUTE . '?' . $name . '=' . $key), 400, 'query_not_allowed');
            $this->assertProblem($this->trigger(['path' => $this->root . '/tv'], ['X-Api-Key' => $key], self::ROUTE . '?' . $name . '=' . $key), 400, 'query_not_allowed');
        }

        $this->assertSame([], $this->queued());
    }

    public function testARevokedOrReplacedKeyNoLongerWorks(): void
    {
        $old = $this->key();
        $new = $this->key();

        $this->assertProblem($this->trigger([], ['X-Api-Key' => $old]), 401, 'unauthenticated');
        $this->trigger([], ['X-Api-Key' => $new])->assertStatus(202);

        service('integrationKey')->revoke((int) $this->admin->id);
        $this->assertProblem($this->trigger([], ['X-Api-Key' => $new]), 401, 'unauthenticated');
    }

    public function testOnlyAFingerprintOfTheKeyIsStored(): void
    {
        $key = $this->key();

        $stored = implode(' ', array_column($this->db->table('settings')->get()->getResultArray(), 'value'));
        $this->assertStringNotContainsString($key, $stored);
        $this->assertStringNotContainsString(substr($key, 4, 20), $stored);
    }

    public function testWrongKeysAreLimitedPerAddressAndThenEvenTheRightOneWaits(): void
    {
        $key = $this->key();

        for ($i = 0; $i < 10; $i++) {
            $this->assertProblem($this->trigger([], ['X-Api-Key' => 'guess-' . $i]), 401, 'unauthenticated');
        }

        $response = $this->trigger([], ['X-Api-Key' => $key]);
        $this->assertProblem($response, 429, 'too_many_attempts');
        $this->assertNotSame('', $response->response()->getHeaderLine('Retry-After'));
        $this->assertSame([], $this->queued());
    }

    public function testRightKeysDoNotUseUpTheAllowance(): void
    {
        $key = $this->key();

        for ($i = 0; $i < 15; $i++) {
            $this->trigger(['eventType' => 'Test'], ['X-Api-Key' => $key])->assertStatus(200);
        }
    }

    public function testTheTestEventOfSonarrAndRadarrAnswersWithoutScanning(): void
    {
        $key = $this->key();

        foreach ([['eventType' => 'Test', 'series' => ['path' => '/tv/Test']], ['eventType' => 'Test', 'movie' => ['folderPath' => '/movies/Test']]] as $body) {
            $response = $this->trigger($body, ['X-Api-Key' => $key]);
            $response->assertStatus(200);
            $this->assertSame(['test' => true, 'libraries' => []], $this->json($response));
        }

        $this->assertSame([], $this->queued());
    }

    public function testAnImportOfSonarrScansTheLibraryHoldingTheSeries(): void
    {
        $key  = $this->key();
        $body = [
            'eventType'   => 'Download',
            'series'      => ['title' => 'Show', 'path' => $this->root . '/tv/Show (2020)'],
            'episodes'    => [['seasonNumber' => 1, 'episodeNumber' => 2]],
            'episodeFile' => ['relativePath' => 'Season 01/Show - S01E02.mkv'],
        ];

        $this->trigger($body, ['X-Api-Key' => $key])->assertStatus(202);

        $this->assertSame([$this->shows->id], $this->queued());
    }

    public function testAPathOfAnotherContainerScansEveryLibraryOfTheKindTheSenderDealsIn(): void
    {
        $key = $this->key();

        $this->trigger(['eventType' => 'Download', 'movie' => ['folderPath' => '/movies/Film (2021)'], 'movieFile' => ['relativePath' => 'Film.mkv']], ['X-Api-Key' => $key])->assertStatus(202);
        $this->assertSame([$this->films->id, $this->mixed->id], $this->queued());
    }

    public function testAPlainPathThatMatchesNoFolderScansEveryEnabledLibrary(): void
    {
        $key = $this->key();
        service('libraries')->update($this->mixed->id, 'Everything', null, false);

        $response = $this->trigger(['path' => '/somewhere/else'], ['X-Api-Key' => $key]);

        $response->assertStatus(202);
        $this->assertSame([$this->films->id, $this->shows->id], $this->queued());
    }

    public function testAScanAlreadyWaitingIsNotQueuedTwice(): void
    {
        $key = $this->key();

        $this->trigger(['path' => $this->root . '/tv'], ['X-Api-Key' => $key])->assertStatus(202);
        $this->trigger(['path' => $this->root . '/tv'], ['X-Api-Key' => $key])->assertStatus(202);

        $this->assertSame(1, $this->db->table('jobs')->where('type', 'scan_library')->countAllResults());
    }

    public function testABodyThatIsNoJsonObjectIsRefused(): void
    {
        $key               = $this->key();
        $this->headers     = ['X-Api-Key' => $key, 'Content-Type' => 'application/json'];
        $this->requestBody = '"just a string"';

        $this->assertProblem($this->send('POST', self::ROUTE), 400, 'invalid_body');
    }

    public function testWebhookBodiesAreReadAsSonarrAndRadarrSendThem(): void
    {
        $this->assertSame(
            ['test' => false, 'kind' => 'shows', 'paths' => ['/tv/Show/Season 1/e.mkv', '/tv/Show']],
            ScanTrigger::parse(['eventType' => 'Download', 'series' => ['path' => '/tv/Show/'], 'episodeFile' => ['relativePath' => 'Season 1/e.mkv']]),
        );
        $this->assertSame(
            ['test' => false, 'kind' => 'movies', 'paths' => ['/films/A/a.mkv', '/movies/A']],
            ScanTrigger::parse(['eventType' => 'Rename', 'movie' => ['folderPath' => '/movies/A'], 'movieFile' => ['path' => '/films/A/a.mkv']]),
        );
        $this->assertSame(['test' => true, 'kind' => 'any', 'paths' => []], ScanTrigger::parse(['eventType' => 'test']));
        // Relative paths, climbing and control characters are ignored; Windows separators are turned.
        $this->assertSame([], ScanTrigger::parse(['path' => 'relative/x'])['paths']);
        $this->assertSame([], ScanTrigger::parse(['path' => '/tv/../etc'])['paths']);
        $this->assertSame([], ScanTrigger::parse(['path' => "/tv/a\nb"])['paths']);
        $this->assertSame(['/tv/a'], ScanTrigger::parse(['path' => '/tv//a/'])['paths']);
        $this->assertSame([], ScanTrigger::parse(['path' => ['/tv']])['paths']);
    }

    public function testAFolderMatchesOnlyItselfAndWhatLiesBelowIt(): void
    {
        $this->assertTrue(ScanTrigger::isWithin('/media/tv', '/media/tv'));
        $this->assertTrue(ScanTrigger::isWithin('/media/tv/Show', '/media/tv/'));
        $this->assertFalse(ScanTrigger::isWithin('/media/tv2/Show', '/media/tv'));
        $this->assertFalse(ScanTrigger::isWithin('/media', '/media/tv'));
    }

    public function testTheKeyIsMadeShownOnceAndRevokedWithThePasswordAndAudited(): void
    {
        $this->watchAs($this->admin);

        $this->submit('admin/integrations/key')->assertStatus(302);
        $this->assertSame(lang('Identity.error.confirmationRequired'), $this->flashed('error'));
        $this->assertNull(service('integrationKey')->createdAt());

        $page = $this->confirmed('admin/integrations/key');
        $page->assertStatus(200);
        $this->assertSame(1, preg_match('/value="(pms_[A-Za-z0-9_-]{40,})"/', (string) $page->response()->getBody(), $match));
        $this->assertTrue(service('integrationKey')->matches($match[1]));
        $this->assertCount(1, $this->audited('integrations.key_created'));

        // Shown once: the page does not carry it again.
        $this->assertStringNotContainsString($match[1], $this->body('admin/integrations'));

        $this->confirmed('admin/integrations/key/revoke')->assertStatus(302);
        $this->assertFalse(service('integrationKey')->matches($match[1]));
        $this->assertCount(1, $this->audited('integrations.key_revoked'));
        $this->assertStringNotContainsString($match[1], json_encode($this->db->table('audit_events')->get()->getResultArray(), JSON_THROW_ON_ERROR));
    }

    public function testMembersCannotReachThePage(): void
    {
        $this->watchAs($this->ana);

        $this->visit('admin/integrations')->assertStatus(403);
        $this->confirmed('admin/integrations/key')->assertStatus(403);
        $this->assertNull(service('integrationKey')->createdAt());
    }
}
