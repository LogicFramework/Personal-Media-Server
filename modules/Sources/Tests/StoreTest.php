<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use DateTimeImmutable;
use Modules\Sources\Discovery\ExternalItem;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Repositories\DatabaseHostLedger;
use Modules\Sources\Repositories\ItemRepository;
use Modules\Sources\Tests\Support\SourcesDatabaseTestCase;

/**
 * The tables behind the fetcher and the discovery.
 *
 * @internal
 */
final class StoreTest extends SourcesDatabaseTestCase
{
    public function testItemsAreAddedOnceAndRefreshedNeverRemoved(): void
    {
        $source = $this->sourceId();
        $items  = new ItemRepository($this->db);
        $first  = new ExternalItem(ExternalItem::EPISODE, 'Ember', 'https://example.org/e1', 1, 1, new DateTimeImmutable('2026-12-01 10:00:00 UTC'), 'https://example.org/e1.mp4', 'g1');
        $second = new ExternalItem(ExternalItem::MOVIE, 'Harbor', 'https://example.org/m');

        $this->assertSame(['added' => 2, 'seen' => 2], $items->record($source, [$first, $second]));

        // The same run again, with the title changed and without the second item.
        $renamed = new ExternalItem(ExternalItem::EPISODE, 'Ember (renamed)', 'https://example.org/e1', 1, 1, null, null, 'g1');
        $this->assertSame(['added' => 0, 'seen' => 1], $items->record($source, [$renamed]));
        $this->assertSame(['added' => 0, 'seen' => 0], $items->record($source, []));

        $rows = $items->latest($source);
        $this->assertCount(2, $rows, 'what a run did not see stays');
        $episode = array_values(array_filter($rows, static fn (array $r): bool => $r['kind'] === 'episode'))[0];
        $this->assertSame('Ember (renamed)', $episode['name']);
        $this->assertSame('https://example.org/e1.mp4', $episode['enclosure_url'], 'a known date or enclosure is not lost');
        $this->assertNotNull($episode['published_at']);
    }

    public function testSourceDeletionRemovesItsItems(): void
    {
        $source = $this->sourceId();
        (new ItemRepository($this->db))->record($source, [new ExternalItem(ExternalItem::MOVIE, 'Harbor', 'https://example.org/m')]);

        $this->db->table('external_sources')->delete(['id' => $source]);

        $this->assertSame(0, $this->db->table('external_items')->countAllResults());
    }

    public function testTheHostLedgerSurvivesAcrossInstances(): void
    {
        $now    = 1_800_000_000;
        $ledger = new DatabaseHostLedger($this->db);

        $this->assertSame([0, 0, 0, null, null], [$ledger->lastRequestAt('a.test'), $ledger->requestsOnDay('a.test', '2027-01-15'), $ledger->notBefore('a.test'), $ledger->blockedReason('a.test'), $ledger->robots('a.test')]);

        $ledger->recordRequest('a.test', $now, true);
        $ledger->recordRequest('a.test', $now + 2, false);
        $ledger->recordRequest('a.test', $now + 4, true);
        $ledger->backOffUntil('a.test', $now + 500);
        $ledger->backOffUntil('a.test', $now + 100);
        $ledger->block('a.test', 'HTTP 403');
        $ledger->storeRobots('a.test', "User-agent: *\nDisallow: /x\n", $now);

        $other = new DatabaseHostLedger($this->db);
        $day   = gmdate('Y-m-d', $now);

        $this->assertSame($now + 4, $other->lastRequestAt('a.test'));
        $this->assertSame(3, $other->requestsOnDay('a.test', $day));
        $this->assertSame(0, $other->requestsOnDay('a.test', '1999-01-01'));
        $this->assertSame($now + 500, $other->notBefore('a.test'));
        $this->assertSame('HTTP 403', $other->blockedReason('a.test'));
        $this->assertSame(['text' => "User-agent: *\nDisallow: /x\n", 'fetchedAt' => $now], $other->robots('a.test'));

        $other->unblock('a.test');
        $this->assertNull($ledger->blockedReason('a.test'));
        $this->assertSame(0, $ledger->notBefore('a.test'));

        // A new day starts the count again; the unpaced request left the delay alone.
        $ledger->recordRequest('a.test', $now + 86_400, false);
        $this->assertSame([1, $now + 4], [$ledger->requestsOnDay('a.test', gmdate('Y-m-d', $now + 86_400)), $ledger->lastRequestAt('a.test')]);
    }

    public function testTheFetcherWorksOnTheDatabaseLedger(): void
    {
        $net    = new Support\FakeNetwork();
        $now    = 1_800_000_000;
        $ledger = new DatabaseHostLedger($this->db);
        $net->names['example.org'] = ['93.184.216.34'];
        $net->page('example.org/robots.txt', "User-agent: *\nDisallow: /no\n", ['content-type' => 'text/plain']);
        $net->page('example.org/yes', 'ok', ['content-type' => 'text/html']);
        $fetch = static fn (int $at): Fetcher => new Fetcher(new \Modules\Sources\Fetch\UrlPolicy(), $net, new \Modules\Sources\Fetch\AddressGuard(), $net, new DatabaseHostLedger(\Config\Database::connect()), 'PersonalMediaServer', static fn (): bool => true, static fn (): int => $at);
        $rules = new \Modules\Sources\Fetch\FetchRules(['example.org']);

        $this->assertSame('ok', $fetch($now)->get('https://example.org/yes', $rules)->body);
        $this->assertCount(2, $net->requests);

        // A new instance (another job) knows the robots.txt and the pace of the first.
        try {
            $fetch($now + 1)->get('https://example.org/yes', $rules);
            $this->fail('Not paced.');
        } catch (\Modules\Sources\Fetch\FetchException $e) {
            $this->assertSame('throttled', $e->reason);
        }

        $this->assertSame('ok', $fetch($now + 10)->get('https://example.org/yes', $rules)->body);
        $this->assertCount(3, $net->requests, 'robots.txt was not read again');
        unset($ledger);
    }
}
