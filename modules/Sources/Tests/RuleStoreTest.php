<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use Modules\Sources\Discovery\AdapterRegistry;
use Modules\Sources\Discovery\DiscoveryChain;
use Modules\Sources\Discovery\RulesAdapter;
use Modules\Sources\Discovery\SourceEndpoint;
use Modules\Sources\Fetch\AddressGuard;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Fetch\MemoryHostLedger;
use Modules\Sources\Fetch\UrlPolicy;
use Modules\Sources\Repositories\RuleSetRepository;
use Modules\Sources\Rules\InvalidRules;
use Modules\Sources\Rules\RuleValidator;
use Modules\Sources\Rules\ValidationReport;
use Modules\Sources\Tests\Support\FakeNetwork;
use Modules\Sources\Tests\Support\SourcesDatabaseTestCase;

/**
 * Versions, approval and rollback of rule sets, and their reuse (EXT-04, T9.5).
 *
 * @internal
 */
final class RuleStoreTest extends SourcesDatabaseTestCase
{
    private RuleSetRepository $sets;
    private int $source;
    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sets   = new RuleSetRepository($this->db);
        $this->source = $this->sourceId();
        $this->db->table('users')->insert(['username' => 'keeper', 'active' => 1]);
        $this->admin = (int) $this->db->insertID();
    }

    /** @return array<string, mixed> */
    private function rules(string $title = '.series a'): array
    {
        $rules                              = json_decode((string) file_get_contents(__DIR__ . '/fixtures/episode-rules.json'), true, 16, JSON_THROW_ON_ERROR);
        $rules['fields']['show_title']['css'] = $title;

        return $rules;
    }

    private function report(bool $passed = true): ValidationReport
    {
        return new ValidationReport([['check' => 'count', 'passed' => $passed, 'detail' => 'x']], 3, []);
    }

    private function statusOf(int $id): string
    {
        return (string) $this->sets->find($id)['status'];
    }

    public function testACandidateIsNotUsedUntilAnAdministratorApprovesIt(): void
    {
        $id = $this->sets->addCandidate($this->source, $this->rules(), 'manual', $this->report());

        $this->assertSame('candidate', $this->statusOf($id));
        $this->assertNull($this->sets->active($this->source, 'episode_list'));

        $this->sets->activate($id, $this->admin);

        $active = $this->sets->active($this->source, 'episode_list');
        $this->assertSame([$id, 'active', $this->admin], [(int) $active['id'], $active['status'], (int) $active['approved_by']]);
        $this->assertSame('.series a', $active['rules']['fields']['show_title']['css']);
    }

    public function testRulesThatBreakTheSchemaOrFailValidationCannotBecomeActive(): void
    {
        $bad = $this->rules();
        $bad['code'] = 'x';

        try {
            $this->sets->addCandidate($this->source, $bad, 'ai', $this->report());
            $this->fail('Invalid rules were stored.');
        } catch (InvalidRules) {
            $this->assertSame(0, $this->db->table('extraction_rule_sets')->countAllResults());
        }

        $failed = $this->sets->addCandidate($this->source, $this->rules(), 'ai', $this->report(false));
        $this->assertSame('rejected', $this->statusOf($failed), 'kept for the record');

        $this->expectException(\RuntimeException::class);
        $this->sets->activate($failed, $this->admin);
    }

    public function testNewVersionsRetireTheOldAndRollbackBringsItBack(): void
    {
        $v1 = $this->sets->addCandidate($this->source, $this->rules('.one a'), 'manual', $this->report());
        $this->sets->activate($v1, $this->admin);
        $v2 = $this->sets->addCandidate($this->source, $this->rules('.two a'), 'ai', $this->report());
        $this->sets->activate($v2, $this->admin);
        $v3 = $this->sets->addCandidate($this->source, $this->rules('.three a'), 'ai', $this->report());

        $this->assertSame(['retired', 'active', 'candidate'], [$this->statusOf($v1), $this->statusOf($v2), $this->statusOf($v3)]);
        $this->assertSame([3, 2, 1], array_map('intval', array_column($this->sets->versions($this->source, 'episode_list'), 'version')));

        $this->assertSame($v1, $this->sets->rollback($this->source, 'episode_list', $this->admin));
        $this->assertSame(['active', 'retired'], [$this->statusOf($v1), $this->statusOf($v2)]);
        $this->assertSame('.one a', $this->sets->active($this->source, 'episode_list')['rules']['fields']['show_title']['css']);

        // Nothing before the first version, and a named version works too.
        $this->assertNull($this->sets->rollback($this->source, 'episode_list', $this->admin));
        $this->assertSame($v2, $this->sets->rollback($this->source, 'episode_list', $this->admin, 2));
        $this->assertSame(1, $this->db->table('extraction_rule_sets')->whereIn('status', ['active', 'degraded'])->countAllResults(), 'one active rule set at a time');
    }

    public function testADegradedRuleSetStaysInUseAndOtherSourcesAreIndependent(): void
    {
        $id = $this->sets->addCandidate($this->source, $this->rules(), 'manual', $this->report());
        $this->sets->activate($id, $this->admin);
        $this->sets->degrade($id);

        $this->assertSame('degraded', $this->sets->active($this->source, 'episode_list')['status']);
        $this->assertNull($this->sets->active($this->sourceId('Other'), 'episode_list'));
    }

    public function testStoredRulesAreReusedWithoutAnyAiCall(): void
    {
        $net = new FakeNetwork();
        $net->names['example.org'] = ['93.184.216.34'];
        $net->page('example.org/robots.txt', '', ['content-type' => 'text/plain']);
        $net->page('example.org/episodes', (string) file_get_contents(__DIR__ . '/fixtures/episodes.html'), ['content-type' => 'text/html']);
        $net->page('example.org/page/2', '<html><body><article class="episode"><div class="series"><a>Ember</a></div><span class="meta">S02E07</span><a class="permalink" href="/ember/2/7">x</a></article></body></html>', ['content-type' => 'text/html']);

        $rules  = new FetchRules(['example.org'], dailyCap: 100);
        $report = (new RuleValidator(minItems: 3))->validate($this->rules(), [['url' => 'https://example.org/episodes', 'html' => (string) file_get_contents(__DIR__ . '/fixtures/episodes.html')]], $rules);
        $id     = $this->sets->addCandidate($this->source, $this->rules(), 'manual', $report);
        $this->sets->activate($id, $this->admin);

        $now     = 1_800_000_000;
        $fetcher = new Fetcher(new UrlPolicy(), $net, new AddressGuard(), $net, new MemoryHostLedger(), 'PersonalMediaServer', static fn (): bool => true, static function () use (&$now): int {
            return $now;
        }, static function (int $s) use (&$now): void {
            $now += $s;
        });
        $source  = new SourceEndpoint('https://example.org/', $rules, [], null, $this->source, ['episode_list' => ['https://example.org/episodes']]);
        $chain   = new DiscoveryChain(new AdapterRegistry([], new RulesAdapter($this->sets)));

        // Every other method finds nothing on these pages, so the stored rules answer.
        $first = $chain->discover($fetcher, $source);

        $this->assertSame('rules', $first->method);
        $this->assertSame(['Ember 2x5', 'Ember 2x6', 'Northern Road 1x3', 'Ember 2x7'], array_map(static fn ($i): string => "{$i->name} {$i->seasonNumber}x{$i->episodeNumber}", $first->items), 'the second page follows the pagination');

        // Again, and again: the same rules, only pages are fetched and there is nothing else to call.
        $now += 100;
        $this->assertSame('rules', $chain->discover($fetcher, $source)->method);
        $this->assertSame([], array_filter($net->urls(), static fn (string $u): bool => ! str_starts_with($u, 'https://example.org/')), 'only the source was contacted');
    }
}
