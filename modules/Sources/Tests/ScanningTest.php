<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use Config\Encryption;
use Config\Services;
use Modules\Sources\Ai\AiGate;
use Modules\Sources\Ai\AiLimits;
use Modules\Sources\Ai\AiProviderFactory;
use Modules\Sources\Ai\KeyVault;
use Modules\Sources\Analysis\RuleAnalyzer;
use Modules\Sources\Config\Registrar;
use Modules\Sources\Config\Sources;
use Modules\Sources\Discovery\AdapterRegistry;
use Modules\Sources\Discovery\DiscoveryChain;
use Modules\Sources\Discovery\RulesAdapter;
use Modules\Sources\Fetch\AddressGuard;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Fetch\MemoryHostLedger;
use Modules\Sources\Fetch\UrlPolicy;
use Modules\Sources\Repositories\AiProviderRepository;
use Modules\Sources\Repositories\AiUsageRepository;
use Modules\Sources\Repositories\ItemRepository;
use Modules\Sources\Repositories\RuleSetRepository;
use Modules\Sources\Repositories\SourceRepository;
use Modules\Sources\Repositories\SourceStateRepository;
use Modules\Sources\Rules\ValidationReport;
use Modules\Sources\Scanning\ScanOutcome;
use Modules\Sources\Scanning\SourceScanner;
use Modules\Sources\Tests\Support\FakeAiHttp;
use Modules\Sources\Tests\Support\FakeNetwork;
use Modules\Sources\Tests\Support\SourcesDatabaseTestCase;

/**
 * Scheduling and self-healing (EXT-05, EXT-08, X5, T9.8): errors never ask an AI, a
 * layout change does only after two bad runs, and cool-down and attempt limit hold.
 *
 * @internal
 */
final class ScanningTest extends SourcesDatabaseTestCase
{
    private FakeNetwork $net;
    private FakeAiHttp $http;
    private RuleSetRepository $sets;
    private SourceStateRepository $state;
    private SourceScanner $scanner;
    private int $source;
    private int $oldRules;

    protected function setUp(): void
    {
        parent::setUp();

        $config      = new Encryption();
        $config->key = str_repeat('k', 32);

        $this->http  = new FakeAiHttp();
        $this->net   = new FakeNetwork();
        $this->sets  = new RuleSetRepository($this->db);
        $this->state = new SourceStateRepository($this->db);

        $this->net->names['example.org'] = ['93.184.216.34'];
        $this->net->page('example.org/robots.txt', '', ['content-type' => 'text/plain']);
        $this->net->page('example.org/episodes', (string) file_get_contents(__DIR__ . '/fixtures/episodes.html'));

        $providers = new AiProviderRepository($this->db, new KeyVault(Services::encrypter($config, false)));
        $sources   = new SourceRepository($this->db);
        $provider  = $providers->add('openai', 'Test', 'm-1', null, 'sk-test-1122334455', 1.0, 2.0);
        $providers->setEnabled($provider, true);

        $this->source = $this->sourceId();
        $sources->allowAi($this->source, true);
        $this->db->table('external_sources')->where('id', $this->source)->update([
            'enabled'        => true,
            'allowed_hosts'  => json_encode(['example.org']),
            'method_config'  => json_encode(['rule_pages' => ['episode_list' => ['https://example.org/episodes']]]),
            'ai_provider_id' => $provider,
        ]);

        $report         = new ValidationReport([['check' => 'count', 'passed' => true, 'detail' => '3']], 3, []);
        $rules          = json_decode((string) file_get_contents(__DIR__ . '/fixtures/episode-rules.json'), true, 16, JSON_THROW_ON_ERROR);
        $this->oldRules = $this->sets->addCandidate($this->source, $rules, 'manual', $report);
        $this->sets->activate($this->oldRules, null);

        $now     = 1_800_000_000;
        $fetcher = new Fetcher(new UrlPolicy(), $this->net, new AddressGuard(), $this->net, new MemoryHostLedger(), 'PersonalMediaServer', static fn (): bool => true, static function () use (&$now): int {
            return $now;
        }, static function (int $s) use (&$now): void {
            $now += $s;
        });
        $gate = new AiGate($providers, new AiUsageRepository($this->db), $sources, new AiProviderFactory(fn (string $h): FakeAiHttp => $this->http, fn (): FakeAiHttp => $this->http), new AiLimits(monthlyBudget: 10.0, requestsPerSourcePerDay: 50, monthlyRequests: 500));

        $this->scanner = new SourceScanner(
            $fetcher,
            new DiscoveryChain(new AdapterRegistry([], new RulesAdapter($this->sets))),
            $this->sets,
            new ItemRepository($this->db),
            $this->state,
            new RuleAnalyzer($gate, $this->sets),
            static fn (): float => 0.0,
        );
    }

    protected function tearDown(): void
    {
        config(Sources::class)->enabled = false;

        parent::tearDown();
    }

    private function newLayout(): void
    {
        $this->net->page('example.org/episodes', '<!DOCTYPE html><html><body><ul class="grid">'
            . '<li class="row"><h3 class="show">Ember</h3><p class="num">S02E05</p><time datetime="2026-12-05">5 Dec</time><a class="go" href="/ember/2/5">Watch</a></li>'
            . '<li class="row"><h3 class="show">Ember</h3><p class="num">S02E06</p><time datetime="2026-12-08">8 Dec</time><a class="go" href="/ember/2/6">Watch</a></li>'
            . '<li class="row"><h3 class="show">Northern Road</h3><p class="num">S01E03</p><time datetime="2026-12-02">2 Dec</time><a class="go" href="https://example.org/nr/1/3">Watch</a></li>'
            . '</ul></body></html>');
    }

    private function modelAnswersWithRulesForTheNewLayout(): void
    {
        $rules = [
            'schema_version' => 1,
            'page_type'      => 'episode_list',
            'item'           => ['css' => 'li.row'],
            'fields'         => [
                'show_title'     => ['css' => '.show', 'take' => 'text'],
                'season_number'  => ['css' => '.num', 'take' => 'text', 'parse' => 'season_number'],
                'episode_number' => ['css' => '.num', 'take' => 'text', 'parse' => 'episode_number'],
                'published_at'   => ['css' => 'time', 'take' => 'attr:datetime', 'parse' => 'date_iso'],
                'canonical_url'  => ['css' => 'a.go', 'take' => 'attr:href', 'parse' => 'url'],
            ],
        ];
        $this->http->answer(['choices' => [['message' => ['content' => json_encode($rules, JSON_THROW_ON_ERROR)]]], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 200]]);
    }

    private function modelAnswersNonsense(): void
    {
        $this->http->answer(['choices' => [['message' => ['content' => 'I cannot help with that.']]], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 20]]);
    }

    /** @return array<string, mixed> */
    private function sourceRow(): array
    {
        return $this->state->find($this->source) ?? [];
    }

    private function ruleStatus(int $id): string
    {
        return (string) ($this->sets->find($id)['status'] ?? '');
    }

    private function itemCount(): int
    {
        return $this->db->table('external_items')->where('source_id', $this->source)->countAllResults();
    }

    private function expireCooldown(): void
    {
        $this->db->table('external_sources')->where('id', $this->source)->update(['regeneration_cooldown_until' => gmdate('Y-m-d H:i:s', time() - 60)]);
    }

    public function testAGoodScanRecordsItemsAndSchedulesTheNextWithinTheJitter(): void
    {
        $outcome = $this->scanner->scan($this->source);

        $this->assertSame(ScanOutcome::OK, $outcome->status);
        $this->assertSame(3, $outcome->found);
        $this->assertSame(3, $this->itemCount());
        $this->assertSame('ok', $this->sourceRow()['status']);
        $this->assertSame(3, (int) $this->sourceRow()['last_item_count']);

        $runs = $this->state->runs($this->source);
        $this->assertCount(1, $runs);
        $this->assertSame('ok', $runs[0]['status']);
        $this->assertSame(3, (int) $runs[0]['items_found']);

        $wait = strtotime((string) $this->sourceRow()['next_scan_at']) - time();
        $this->assertGreaterThan(719 * 60, $wait);
        $this->assertLessThan(721 * 60, $wait);
        $this->assertSame([], $this->state->due(), 'it is not due again yet');
    }

    public function testTheJitterStaysWithinTenPercent(): void
    {
        $scanner = new SourceScanner(
            $this->scannerFetcher(),
            new DiscoveryChain(new AdapterRegistry([], new RulesAdapter($this->sets))),
            $this->sets,
            new ItemRepository($this->db),
            $this->state,
            null,
            static fn (): float => 5.0,
        );
        $scanner->scan($this->source);

        $wait = strtotime((string) $this->sourceRow()['next_scan_at']) - time();
        $this->assertLessThanOrEqual(792 * 60 + 5, $wait, 'a wild jitter is clamped to ten percent');
    }

    private function scannerFetcher(): Fetcher
    {
        $now = 1_800_000_000;

        return new Fetcher(new UrlPolicy(), $this->net, new AddressGuard(), $this->net, new MemoryHostLedger(), 'PersonalMediaServer', static fn (): bool => true, static function () use (&$now): int {
            return $now;
        }, static function (int $s) use (&$now): void {
            $now += $s;
        });
    }

    public function testErrorsNeverAskTheAiAndNeverCountAsBadRuns(): void
    {
        // Unreachable host, a server error and a rate limit: none says anything about the layout.
        $this->net->names = [];
        $this->assertSame(ScanOutcome::ERROR, $this->scanner->scan($this->source)->status);

        $this->net->names['example.org'] = ['93.184.216.34'];
        $this->net->page('example.org/robots.txt', 'down', ['content-type' => 'text/plain'], 503);
        $this->assertSame(ScanOutcome::ERROR, $this->scanner->scan($this->source)->status);

        $this->net->page('example.org/robots.txt', '', ['content-type' => 'text/plain']);
        $this->net->page('example.org/episodes', 'slow down', ['content-type' => 'text/html', 'retry-after' => '120'], 429);
        $this->assertSame(ScanOutcome::ERROR, $this->scanner->scan($this->source)->status);

        $row = $this->sourceRow();
        $this->assertSame(0, (int) $row['consecutive_bad_runs']);
        $this->assertSame('ok', $row['status']);
        $this->assertSame([], $this->http->sent, 'no model was asked');
        $this->assertSame('active', $this->ruleStatus($this->oldRules));
        $this->assertSame(['error', 'error', 'error'], array_column($this->state->runs($this->source), 'status'));
    }

    public function testABlockStopsTheSourceWithoutAskingTheAi(): void
    {
        $this->net->page('example.org/episodes', 'Forbidden', ['content-type' => 'text/html'], 403);

        $this->assertSame(ScanOutcome::BLOCKED, $this->scanner->scan($this->source)->status);
        $this->assertSame('blocked', $this->sourceRow()['status']);
        $this->assertSame([], $this->http->sent);

        // It stays stopped: no scan, no request, not due, until an administrator resumes it.
        $requests = count($this->net->requests);
        $this->assertSame(ScanOutcome::SKIPPED, $this->scanner->scan($this->source)->status);
        $this->assertCount($requests, $this->net->requests);
        $this->assertSame([], $this->state->due());

        $this->state->resume($this->source);
        $this->assertSame([$this->source], $this->state->due());
    }

    public function testALayoutChangeAsksTheAiOnlyAfterTwoBadRuns(): void
    {
        $this->assertSame(ScanOutcome::OK, $this->scanner->scan($this->source)->status);
        $this->newLayout();
        $this->modelAnswersWithRulesForTheNewLayout();

        $first = $this->scanner->scan($this->source);
        $this->assertSame(ScanOutcome::BAD, $first->status);
        $this->assertNull($first->regeneration);
        $this->assertSame([], $this->http->sent, 'one bad run is not enough');
        $this->assertSame('degraded', $this->sourceRow()['status']);
        $this->assertSame('degraded', $this->ruleStatus($this->oldRules));

        $second = $this->scanner->scan($this->source);
        $this->assertSame(ScanOutcome::BAD, $second->status);
        $this->assertSame(ScanOutcome::REGENERATED_CANDIDATE, $second->regeneration);
        $this->assertCount(1, $this->http->sent);

        // The new rules wait for an administrator; the old ones are still the ones in use.
        $this->assertSame('degraded', $this->ruleStatus($this->oldRules));
        $this->assertTrue($this->sets->hasCandidate($this->source, 'episode_list'));
        $this->assertSame($this->oldRules, (int) $this->sets->active($this->source, 'episode_list')['id']);

        // While a candidate waits, further bad runs do not spend more.
        $third = $this->scanner->scan($this->source);
        $this->assertSame(ScanOutcome::REGENERATION_WAITING, $third->regeneration);
        $this->assertCount(1, $this->http->sent);
    }

    public function testDegradedRunsNeverRemoveWhatWasFound(): void
    {
        $this->scanner->scan($this->source);
        $this->newLayout();
        $this->net->page('example.org/episodes', '<html><body><p>Maintenance</p></body></html>');
        $this->scanner->scan($this->source);
        $this->scanner->scan($this->source);

        $this->assertSame(3, $this->itemCount());
        $this->assertSame(3, (int) $this->sourceRow()['last_item_count'], 'the baseline is kept for comparison');
    }

    public function testAnApprovedCandidateRestoresTheSource(): void
    {
        $this->scanner->scan($this->source);
        $this->newLayout();
        $this->modelAnswersWithRulesForTheNewLayout();
        $this->scanner->scan($this->source);
        $this->scanner->scan($this->source);

        $candidate = (int) $this->db->table('extraction_rule_sets')->where('status', 'candidate')->get()->getRowArray()['id'];
        $this->sets->activate($candidate, null);

        $this->assertSame(ScanOutcome::OK, $this->scanner->scan($this->source)->status);
        $this->assertSame('ok', $this->sourceRow()['status']);
        $this->assertSame(0, (int) $this->sourceRow()['consecutive_bad_runs']);
        $this->assertCount(1, $this->http->sent, 'no further request');
    }

    public function testAutoActivationNeedsTheSettingAndAgreementWithKnownItems(): void
    {
        $this->db->table('external_sources')->where('id', $this->source)->update(['auto_activate' => true]);
        $this->scanner->scan($this->source);
        $this->newLayout();
        $this->modelAnswersWithRulesForTheNewLayout();
        $this->scanner->scan($this->source);
        $outcome = $this->scanner->scan($this->source);

        $this->assertSame(ScanOutcome::REGENERATED_ACTIVATED, $outcome->regeneration);
        $this->assertSame('retired', $this->ruleStatus($this->oldRules));
        $this->assertSame('ok', $this->sourceRow()['status']);
        $this->assertNull($this->sets->active($this->source, 'episode_list')['approved_by']);
        $this->assertSame(ScanOutcome::OK, $this->scanner->scan($this->source)->status);
    }

    public function testAnAnswerThatDisagreesWithKnownItemsIsNotActivatedAutomatically(): void
    {
        $this->db->table('external_sources')->where('id', $this->source)->update(['auto_activate' => true]);
        $this->scanner->scan($this->source);

        // The new page lists other things than the source published before: the rules cannot be trusted by themselves.
        $this->net->page('example.org/episodes', '<!DOCTYPE html><html><body><ul class="grid">'
            . '<li class="row"><h3 class="show">Other</h3><p class="num">S01E01</p><time datetime="2026-12-05">5 Dec</time><a class="go" href="/other/1/1">Watch</a></li>'
            . '<li class="row"><h3 class="show">Other</h3><p class="num">S01E02</p><time datetime="2026-12-08">8 Dec</time><a class="go" href="/other/1/2">Watch</a></li>'
            . '<li class="row"><h3 class="show">Other</h3><p class="num">S01E03</p><time datetime="2026-12-02">2 Dec</time><a class="go" href="/other/1/3">Watch</a></li>'
            . '</ul></body></html>');
        $this->modelAnswersWithRulesForTheNewLayout();
        $this->scanner->scan($this->source);
        $outcome = $this->scanner->scan($this->source);

        $this->assertSame(ScanOutcome::REGENERATION_FAILED, $outcome->regeneration);
        $this->assertSame('degraded', $this->ruleStatus($this->oldRules));
    }

    public function testAFailedRegenerationCoolsDownAndThenTheSourceNeedsAttention(): void
    {
        $this->scanner->scan($this->source);
        $this->net->page('example.org/episodes', '<html><body><p>Different</p></body></html>');
        $this->scanner->scan($this->source);

        $this->modelAnswersNonsense();
        $this->assertSame(ScanOutcome::REGENERATION_FAILED, $this->scanner->scan($this->source)->regeneration);
        $this->assertSame(1, (int) $this->sourceRow()['regeneration_attempts']);
        $this->assertCount(1, $this->http->sent);

        // Cool-down: no new request however many bad runs follow.
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(ScanOutcome::REGENERATION_WAITING, $this->scanner->scan($this->source)->regeneration);
        }
        $this->assertCount(1, $this->http->sent);

        $this->expireCooldown();
        $this->modelAnswersNonsense();
        $this->assertSame(ScanOutcome::REGENERATION_FAILED, $this->scanner->scan($this->source)->regeneration);
        $this->assertCount(2, $this->http->sent);
        $this->assertSame('degraded', $this->sourceRow()['status']);

        $this->expireCooldown();
        $this->modelAnswersNonsense();
        $this->assertSame(ScanOutcome::REGENERATION_FAILED, $this->scanner->scan($this->source)->regeneration);
        $this->assertCount(3, $this->http->sent);
        $this->assertSame('needs_attention', $this->sourceRow()['status']);

        // The attempt limit holds: nothing more is sent, even after the cool-down.
        $this->expireCooldown();
        $this->assertSame(ScanOutcome::REGENERATION_WAITING, $this->scanner->scan($this->source)->regeneration);
        $this->assertCount(3, $this->http->sent);
        $this->assertSame('needs_attention', $this->sourceRow()['status']);
        $this->assertSame(3, $this->itemCount());

        // An administrator's resume starts over.
        $this->state->resume($this->source);
        $this->assertSame(0, (int) $this->sourceRow()['regeneration_attempts']);
    }

    public function testACollapsedItemCountIsABadRunToo(): void
    {
        $this->db->table('external_sources')->where('id', $this->source)->update(['last_item_count' => 40]);

        $outcome = $this->scanner->scan($this->source);

        $this->assertSame(ScanOutcome::BAD, $outcome->status);
        $this->assertSame(3, $outcome->found);
        $this->assertSame(1, (int) $this->sourceRow()['consecutive_bad_runs']);
        $this->assertSame(40, (int) $this->sourceRow()['last_item_count']);
    }

    public function testWithoutAProviderOrPermissionNothingIsSentAndTheSourceWaits(): void
    {
        $this->db->table('external_sources')->where('id', $this->source)->update(['ai_provider_id' => null]);
        $this->net->page('example.org/episodes', '<html><body>none</body></html>');
        $this->scanner->scan($this->source);
        $outcome = $this->scanner->scan($this->source);

        $this->assertSame(ScanOutcome::REGENERATION_WAITING, $outcome->regeneration);
        $this->assertSame([], $this->http->sent);
        $this->assertSame('degraded', $this->sourceRow()['status']);
    }

    public function testTheJobsAreRegisteredOnlyWhileTheModuleIsOn(): void
    {
        config(Sources::class)->enabled = false;
        $this->assertSame([], Registrar::Jobs());

        config(Sources::class)->enabled = true;
        /** @var array<string, array<string, array<string, mixed>>> $jobs */
        $jobs = (new \ReflectionMethod(Registrar::class, 'Jobs'))->invoke(null);

        $this->assertSame(['scan_source', 'schedule_sources', 'lookup_shows'], array_keys($jobs['handlers']));
        $this->assertSame('schedule_sources', $jobs['schedule']['sources']['type']);
        $this->assertArrayNotHasKey('download_file', $jobs['handlers'], 'downloads have their own switch');

        config(Sources::class)->downloadsEnabled = true;
        /** @var array<string, array<string, array<string, mixed>>> $withDownloads */
        $withDownloads = (new \ReflectionMethod(Registrar::class, 'Jobs'))->invoke(null);
        config(Sources::class)->downloadsEnabled = false;

        $this->assertArrayHasKey('download_file', $withDownloads['handlers']);
        $this->assertArrayHasKey('schedule_downloads', $withDownloads['handlers']);
    }

    public function testOnlyDueEnabledSourcesAreScheduled(): void
    {
        $second = $this->sourceId('Second');
        $off    = $this->sourceId('Off');
        $this->db->table('external_sources')->where('id', $second)->update(['enabled' => true, 'next_scan_at' => gmdate('Y-m-d H:i:s', time() - 5)]);
        $this->db->table('external_sources')->where('id', $off)->update(['enabled' => false]);

        $this->assertSame([$this->source, $second], $this->state->due(), 'never scanned first, then the one that is due');

        $this->state->scheduleNext($second, 3600);
        $this->assertSame([$this->source], $this->state->due());
    }
}
