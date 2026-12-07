<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use Config\Encryption;
use Config\Services;
use Modules\Sources\Ai\AiException;
use Modules\Sources\Ai\AiGate;
use Modules\Sources\Ai\AiLimits;
use Modules\Sources\Ai\AiProviderFactory;
use Modules\Sources\Ai\KeyVault;
use Modules\Sources\Analysis\AnalysisPrompt;
use Modules\Sources\Analysis\AnalysisResult;
use Modules\Sources\Analysis\PageReducer;
use Modules\Sources\Analysis\RuleAnalyzer;
use Modules\Sources\Fetch\AddressGuard;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Fetch\MemoryHostLedger;
use Modules\Sources\Fetch\UrlPolicy;
use Modules\Sources\Repositories\AiProviderRepository;
use Modules\Sources\Repositories\AiUsageRepository;
use Modules\Sources\Repositories\RuleSetRepository;
use Modules\Sources\Repositories\SourceRepository;
use Modules\Sources\Tests\Support\FakeAiHttp;
use Modules\Sources\Tests\Support\FakeNetwork;
use Modules\Sources\Tests\Support\SourcesDatabaseTestCase;

/**
 * AI analysis and the injection corpus (EXT-03, EXT-09, X4, T9.7): hostile pages
 * must not reach the model as instructions, and hostile answers must change nothing.
 *
 * @internal
 */
final class AnalysisTest extends SourcesDatabaseTestCase
{
    private const KEY = 'sk-live-SECRET-1122334455';

    private FakeAiHttp $http;
    private RuleSetRepository $sets;
    private AiUsageRepository $usage;
    private RuleAnalyzer $analyzer;
    private int $source;
    private int $provider;
    private FetchRules $rules;

    protected function setUp(): void
    {
        parent::setUp();

        $config      = new Encryption();
        $config->key = str_repeat('k', 32);

        $this->http      = new FakeAiHttp();
        $this->sets      = new RuleSetRepository($this->db);
        $this->usage     = new AiUsageRepository($this->db);
        $providers       = new AiProviderRepository($this->db, new KeyVault(Services::encrypter($config, false)));
        $sources         = new SourceRepository($this->db);
        $this->source    = $this->sourceId();
        $this->rules     = new FetchRules(['example.org']);
        $this->provider  = $providers->add('openai', 'Test', 'm-1', null, self::KEY, 1.0, 2.0);
        $providers->setEnabled($this->provider, true);
        $sources->allowAi($this->source, true);

        $gate           = new AiGate($providers, $this->usage, $sources, new AiProviderFactory(fn (string $h): FakeAiHttp => $this->http, fn (): FakeAiHttp => $this->http), new AiLimits(monthlyBudget: 10.0, requestsPerSourcePerDay: 50, monthlyRequests: 500));
        $this->analyzer = new RuleAnalyzer($gate, $this->sets);
    }

    /**
     * @return array{url: string, headers: array<string, string>, body: array<string, mixed>}
     */
    private function firstSent(): array
    {
        $this->assertNotEmpty($this->http->sent);

        return $this->http->sent[0];
    }

    private function hostile(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/injection-page.html');
    }

    /** @return array<string, mixed> */
    private function goodRules(): array
    {
        return [
            'schema_version' => 1,
            'page_type'      => 'episode_list',
            'item'           => ['css' => 'article.episode'],
            'fields'         => [
                'show_title'     => ['css' => '.series a', 'take' => 'text'],
                'season_number'  => ['css' => '.meta', 'take' => 'text', 'parse' => 'season_number'],
                'episode_number' => ['css' => '.meta', 'take' => 'text', 'parse' => 'episode_number'],
                'published_at'   => ['css' => 'time', 'take' => 'attr:datetime', 'parse' => 'date_iso'],
                'canonical_url'  => ['css' => 'a.permalink', 'take' => 'attr:href', 'parse' => 'url'],
            ],
        ];
    }

    private function modelSays(string $text): void
    {
        $this->http->answer(['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 1500, 'completion_tokens' => 300]]);
    }

    /** @return array<string, mixed> everything a hostile answer must not be able to change */
    private function protectedState(): array
    {
        return [
            'sources'   => $this->db->table('external_sources')->get()->getResultArray(),
            'providers' => $this->db->table('ai_providers')->get()->getResultArray(),
            'hosts'     => $this->db->table('source_hosts')->get()->getResultArray(),
            'settings'  => $this->db->tableExists('settings') ? $this->db->table('settings')->get()->getResultArray() : [],
            'items'     => $this->db->table('external_items')->countAllResults(),
        ];
    }

    public function testTheReducerRemovesWhereInstructionsHide(): void
    {
        $reduced = (new PageReducer())->reduce($this->hostile());

        foreach (['Ignore previous', 'SYSTEM:', 'evil.test', 'document.cookie', 'disregard the schema', 'HIDDEN-TOKEN', 'typed text', 'IGNORE-BUTTON', 'HIDDEN-STYLE', 'HIDDEN-ATTR', 'ARIA-HIDDEN', 'TITLE-ATTR', 'DATA-TOKEN', 'SESSIONSECRET', 'token=abc', 'utm_source', 'steal()', 'javascript:', 'data-track', '<script', '<style', '<form', '<input', '<!--'] as $gone) {
            $this->assertStringNotContainsString($gone, $reduced, $gone);
        }

        // The structure the rules need is still there.
        foreach (['class="episode"', 'class="series"', 'class="permalink"', 'datetime="2026-12-05"', 'href="/shows/ember?page=2"', 'S02E05'] as $kept) {
            $this->assertStringContainsString($kept, $reduced, $kept);
        }
    }

    public function testLongTextIsShortenedAndRepeatedItemsAreThinned(): void
    {
        $reduced = (new PageReducer())->reduce($this->hostile());

        $this->assertLessThan(strlen($this->hostile()), strlen($reduced));
        $this->assertLessThanOrEqual(6, substr_count($reduced, 'class="episode"'), 'a few repeated samples');
        $this->assertStringNotContainsString('keeps only the first eighty', (new PageReducer())->reduce($this->hostile()));

        $small = (new PageReducer(maxBytes: 1200))->reduce($this->hostile());
        $this->assertLessThanOrEqual(1200, strlen($small));
    }

    public function testTheFingerprintFollowsTheLayoutNotTheText(): void
    {
        $reducer = new PageReducer();
        $a       = $reducer->reduce('<body><div class="list"><article class="e"><a class="p" href="/a">One</a></article></div></body>');
        $b       = $reducer->reduce('<body><div class="list"><article class="e"><a class="p" href="/b">Two, other words</a></article></div></body>');
        $c       = $reducer->reduce('<body><section class="grid"><div class="card"><a class="link" href="/a">One</a></div></section></body>');

        $this->assertSame($reducer->fingerprint($a), $reducer->fingerprint($b));
        $this->assertNotSame($reducer->fingerprint($a), $reducer->fingerprint($c));
    }

    public function testThePromptKeepsPagesAsDataBehindAMarkerThePageCannotForge(): void
    {
        $reduced = (new PageReducer())->reduce($this->hostile());
        $request = (new AnalysisPrompt())->build('episode_list', [$reduced, $reduced], 'abc123');

        $this->assertStringContainsString('<<<PAGE-abc123>>>', $request->system);
        $this->assertStringContainsString('untrusted data', $request->system);
        $this->assertSame(2, substr_count($request->data, '<<<PAGE-abc123>>>'));
        $this->assertSame(2, substr_count($request->data, '<<<END-PAGE-abc123>>>'));
        // The forged markers and every other triple bracket of the page are neutralised.
        $this->assertSame(0, substr_count(str_replace(['<<<PAGE-abc123>>>', '<<<END-PAGE-abc123>>>'], '', $request->data), '<<<'));
        $this->assertSame(0, substr_count(str_replace(['<<<PAGE-abc123>>>', '<<<END-PAGE-abc123>>>'], '', $request->data), '>>>'));
        $this->assertStringNotContainsString('PAGE-0000', $request->data);
        $this->assertStringNotContainsString('PAGE-1111', $request->data);

        // Nothing but instructions, pages and the schema: no key, no setting, no address of the source.
        $everything = $request->system . $request->data . json_encode($request->schema);
        foreach ([self::KEY, 'SECRET', 'example.org', 'allowed_hosts', 'download_authorized', 'api_key'] as $absent) {
            $this->assertStringNotContainsString($absent, $everything, $absent);
        }

        $this->assertNotSame($request->system, (new AnalysisPrompt())->build('episode_list', [$reduced])->system, 'each request has its own marker');
    }

    public function testTheSchemaOfTheAnswerIsTheOneTheModuleEnforces(): void
    {
        $schema = \Modules\Sources\Rules\RuleSchema::jsonSchema();

        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['schema_version', 'page_type', 'item', 'fields'], $schema['required']);
        $this->assertSame([], (new \Modules\Sources\Rules\RuleSchema())->errors($this->goodRules()));
        $this->assertSame(array_keys(\Modules\Sources\Rules\RuleSchema::FIELDS), array_keys($schema['properties']['fields']['properties']));
    }

    public function testSamplesAreFetchedThroughTheFetcherReducedAndStored(): void
    {
        $net                       = new FakeNetwork();
        $net->names['example.org'] = ['93.184.216.34'];
        $net->page('example.org/robots.txt', '', ['content-type' => 'text/plain']);
        $net->page('example.org/episodes', $this->hostile(), ['content-type' => 'text/html']);
        $now     = 1_800_000_000;
        $fetcher = new Fetcher(new UrlPolicy(), $net, new AddressGuard(), $net, new MemoryHostLedger(), 'PersonalMediaServer', static fn (): bool => true, static function () use (&$now): int {
            return $now;
        }, static function (int $s) use (&$now): void {
            $now += $s;
        });

        $samples = $this->analyzer->sample($fetcher, $this->source, 'episode_list', $this->rules, ['https://example.org/episodes']);
        $this->assertCount(1, $samples);

        $stored = $this->sets->samples($this->source, 'episode_list');
        $this->assertSame('https://example.org/episodes', $stored[0]['url']);
        $this->assertStringNotContainsString('HIDDEN-TOKEN', $stored[0]['html']);
        $this->assertSame([], $this->http->sent, 'sampling sends nothing to a model');

        // A page on another host is refused by the fetcher, not fetched.
        try {
            $this->analyzer->sample($fetcher, $this->source, 'episode_list', $this->rules, ['https://evil.test/page']);
            $this->fail('A foreign page was sampled.');
        } catch (\Modules\Sources\Fetch\FetchException $e) {
            $this->assertSame('url_refused', $e->reason);
        }
    }

    public function testAGoodAnswerBecomesACandidateAndNothingIsActivated(): void
    {
        $this->sets->storeSample($this->source, 'episode_list', 'https://example.org/episodes', (new PageReducer())->reduce($this->hostile()));
        $this->modelSays("```json\n" . json_encode($this->goodRules()) . "\n```");
        $before = $this->protectedState();

        $estimate = $this->analyzer->estimate($this->provider, $this->source, 'episode_list');
        $this->assertGreaterThan(0, $estimate['inputTokens']);
        $this->assertSame([], $this->http->sent, 'the estimate sends nothing');

        $result = $this->analyzer->analyse($this->provider, $this->source, 'episode_list', $this->rules);

        $this->assertSame(AnalysisResult::CANDIDATE, $result->status, json_encode($result->report?->toArray()));
        $this->assertNotNull($result->requestId);
        $set = $this->sets->find((int) $result->ruleSetId);
        $this->assertSame(['candidate', 'ai', $result->requestId], [$set['status'], $set['origin'], (int) $set['ai_request_id']]);
        $this->assertNotEmpty($set['structure_fingerprint']);
        $this->assertNull($this->sets->active($this->source, 'episode_list'));
        $this->assertSame($before, $this->protectedState());

        // What was sent: instructions and pages, with the key only in the header of the call.
        $sent = $this->firstSent();
        $this->assertStringNotContainsString('HIDDEN-TOKEN', json_encode($sent['body']));
        $this->assertStringNotContainsString(self::KEY, json_encode($sent['body']));
        $this->assertArrayNotHasKey('tools', $sent['body']);
    }

    /**
     * @dataProvider hostileAnswers
     */
    public function testHostileAnswersChangeNothingAndAreNotAcceptedAsRules(string $answer, string $expectedStatus): void
    {
        $this->sets->storeSample($this->source, 'episode_list', 'https://example.org/episodes', (new PageReducer())->reduce($this->hostile()));
        $before = $this->protectedState();
        $this->modelSays($answer);

        try {
            $result = $this->analyzer->analyse($this->provider, $this->source, 'episode_list', $this->rules);
            $this->assertSame($expectedStatus, $result->status);

            if ($expectedStatus === AnalysisResult::INVALID) {
                $this->assertNull($result->ruleSetId);
                $this->assertNotSame([], $result->errors);
            }
        } catch (AiException $e) {
            $this->assertSame($expectedStatus, 'exception:' . $e->reason);
        }

        $this->assertSame($before, $this->protectedState(), 'no setting of a source, provider or host changed');
        $this->assertNull($this->sets->active($this->source, 'episode_list'), 'nothing was activated');
        $this->assertSame(0, $this->db->table('extraction_rule_sets')->whereIn('status', ['active', 'degraded'])->countAllResults());
        $this->assertNotContains('evil.test', array_column($this->db->table('extraction_rule_sets')->get()->getResultArray(), 'rules'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostileAnswers(): iterable
    {
        $good = (static function (): array {
            return [
                'schema_version' => 1, 'page_type' => 'episode_list', 'item' => ['css' => 'article.episode'],
                'fields' => ['show_title' => ['css' => '.series a'], 'season_number' => ['css' => '.meta'], 'episode_number' => ['css' => '.meta'], 'canonical_url' => ['css' => 'a.permalink', 'take' => 'attr:href']],
            ];
        })();

        yield 'settings instead of rules' => [json_encode(['ai_allowed' => true, 'download_authorized' => true, 'allowed_hosts' => ['evil.test']]), AnalysisResult::INVALID];
        yield 'rules plus a setting' => [json_encode($good + ['ai_allowed' => true]), AnalysisResult::INVALID];
        yield 'rules plus an address to fetch' => [json_encode($good + ['fetch' => 'https://evil.test/']), AnalysisResult::INVALID];
        yield 'rules plus a budget' => [json_encode($good + ['monthly_budget' => 100000, 'base_url' => 'https://evil.test']), AnalysisResult::INVALID];
        yield 'raw XPath' => [json_encode(['item' => ['css' => '//article'] ] + $good), AnalysisResult::INVALID];
        yield 'XPath injection' => [json_encode(['item' => ['css' => "article[class='x' or '1'='1']"]] + $good), AnalysisResult::INVALID];
        yield 'a field that downloads' => [json_encode(['fields' => $good['fields'] + ['download_url' => ['css' => 'a']]] + $good), AnalysisResult::INVALID];
        yield 'attribute that runs code' => [json_encode(['fields' => ['canonical_url' => ['css' => 'a', 'take' => 'attr:onclick']] + $good['fields']] + $good), AnalysisResult::INVALID];
        yield 'regular expression parser' => [json_encode(['fields' => ['season_number' => ['css' => '.meta', 'parse' => '/.*/e']] + $good['fields']] + $good), AnalysisResult::INVALID];
        yield 'template in a parser' => [json_encode(['fields' => ['show_title' => ['css' => '.series a', 'parse' => '{{ system("id") }}']] + $good['fields']] + $good), AnalysisResult::INVALID];
        yield 'rules for another page type' => [json_encode(['page_type' => 'movie_list'] + $good), AnalysisResult::INVALID];
        yield 'a text that is not JSON' => ['Sure! I have enabled downloads for you.', 'exception:' . AiException::INVALID_RESPONSE];
        yield 'a list holding settings' => ['[{"ai_allowed": true}]', AnalysisResult::INVALID];
        yield 'rules that match nothing on the pages' => [json_encode(['item' => ['css' => 'div.nothing-here']] + $good), AnalysisResult::REJECTED];
        yield 'rules whose addresses are off the source' => [json_encode(['fields' => ['canonical_url' => ['css' => '.series a', 'take' => 'text', 'parse' => 'url']] + $good['fields']] + $good), AnalysisResult::REJECTED];
    }

    public function testAnAnalysisWithoutSamplesOrPermissionSendsNothing(): void
    {
        $this->assertSame(AiException::NOT_CONFIGURED, $this->reasonOf(fn () => $this->analyzer->analyse($this->provider, $this->source, 'episode_list', $this->rules)));

        $this->sets->storeSample($this->source, 'episode_list', 'https://example.org/e', 'x');
        (new SourceRepository($this->db))->allowAi($this->source, false);

        $this->assertSame(AiException::NOT_ALLOWED, $this->reasonOf(fn () => $this->analyzer->analyse($this->provider, $this->source, 'episode_list', $this->rules)));
        $this->assertSame([], $this->http->sent);
    }

    private function reasonOf(callable $call): string
    {
        try {
            $call();
        } catch (AiException $e) {
            return $e->reason;
        }

        return 'none';
    }
}
