<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use InvalidArgumentException;
use Modules\Sources\Repositories\SourceCatalog;
use Modules\Sources\Repositories\SourceStateRepository;
use Modules\Sources\Tests\Support\SourcesDatabaseTestCase;

/**
 * Adding a source from its address alone, adding show pages, and scanning only what is followed.
 *
 * @internal
 */
final class SimpleSourcesTest extends SourcesDatabaseTestCase
{
    private function row(int $id): array
    {
        return $this->db->table('external_sources')->where('id', $id)->get()->getRowArray();
    }

    private function admin(): int
    {
        $this->db->table('users')->insert(['username' => 'admin' . random_int(1, 999_999)]);

        return (int) $this->db->insertID();
    }

    public function testASourceNeedsNothingButItsAddress(): void
    {
        $id  = (new SourceCatalog($this->db))->createFromAddress('https://www1.example.org/', [], $this->admin());
        $row = $this->row($id);

        $this->assertSame('example.org', $row['name']);
        $this->assertSame(['www1.example.org'], json_decode($row['allowed_hosts'], true));
        $this->assertSame(SourceCatalog::DEFAULT_INTERVAL, (int) $row['scan_interval_minutes']);
        $this->assertSame(360, (int) $row['scan_interval_minutes']);
        $this->assertSame(1, (int) $row['enabled']);
        $this->assertSame(0, (int) $row['ai_allowed']);
        $this->assertNull($row['ai_provider_id']);
    }

    public function testTheOnlyAiProviderIsUsedAndSeveralAreLeftToTheAdministrator(): void
    {
        $catalog = new SourceCatalog($this->db);
        $this->db->table('ai_providers')->insert(['kind' => 'deepseek', 'label' => 'A', 'model' => 'm']);
        $one = (int) $this->db->insertID();

        $single = $this->row($catalog->createFromAddress('https://a.example.org/', [['id' => $one]], $this->admin()));
        $this->assertSame([1, $one], [(int) $single['ai_allowed'], (int) $single['ai_provider_id']]);

        $many = $this->row($catalog->createFromAddress('https://b.example.org/', [['id' => $one], ['id' => $one + 1]], $this->admin()));
        $this->assertSame(0, (int) $many['ai_allowed']);
        $this->assertNull($many['ai_provider_id']);
    }

    public function testShowPagesAreAddedOnlyOnTheSourcesOwnHosts(): void
    {
        $catalog = new SourceCatalog($this->db);
        $id      = $catalog->createFromAddress('https://example.org/', [], $this->admin());

        $catalog->addShowPage($id, 'https://example.org/seriale/ember/');
        $catalog->addShowPage($id, 'https://example.org/seriale/ember/');
        $config = json_decode($this->row($id)['method_config'], true);
        $this->assertSame(['https://example.org/seriale/ember/'], $config['rule_pages']['episode_list']);

        try {
            $catalog->addShowPage($id, 'https://elsewhere.example/ember/');
            $this->fail('Another host must be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Sources.error.addressHost', $e->getMessage());
        }

        $catalog->removeShowPage($id, 'https://example.org/seriale/ember/');
        $this->assertArrayNotHasKey('episode_list', json_decode($this->row($id)['method_config'], true)['rule_pages'] ?? []);
    }

    public function testASourceTakesTheTitleOfItsOnlyShowAndKeepsAChosenName(): void
    {
        $catalog = new SourceCatalog($this->db);
        $state   = new SourceStateRepository($this->db);
        $id      = $catalog->createFromAddress('https://www1.example.org/', [], $this->admin());
        $page    = 'https://www1.example.org/anne/';
        $catalog->addShowPage($id, $page);

        $state->rememberShowTitles($id, [$page => 'Anne Yarisi – Cealaltă Mamă']);
        $this->assertSame('Anne Yarisi – Cealaltă Mamă', $this->row($id)['name']);

        // A name chosen by the administrator is not replaced.
        $this->db->table('external_sources')->where('id', $id)->update(['name' => 'Mine']);
        $state->rememberShowTitles($id, [$page => 'Other']);
        $this->assertSame('Mine', $this->row($id)['name']);
    }

    public function testAnAddressWithAPathIsTakenAsAShowPage(): void
    {
        $catalog = new SourceCatalog($this->db);
        $id      = $catalog->createFromAddress('https://example.org/anne/', [], $this->admin());

        $this->assertSame(['https://example.org/anne/'], json_decode($this->row($id)['method_config'], true)['rule_pages']['episode_list']);
    }

    public function testAShowPageAddressCanBeCorrected(): void
    {
        $catalog = new SourceCatalog($this->db);
        $id      = $catalog->createFromAddress('https://example.org/', [], $this->admin());
        $catalog->addShowPage($id, 'https://example.org/typo/');

        $catalog->replaceShowPage($id, 'https://example.org/typo/', 'https://example.org/right/');

        $this->assertSame(['https://example.org/right/'], json_decode($this->row($id)['method_config'], true)['rule_pages']['episode_list']);
    }

    public function testASourceIsScannedOnceAndThenOnlyWhileAShowOfItIsFollowed(): void
    {
        $id    = $this->sourceId();
        $this->db->table('external_sources')->where('id', $id)->update(['enabled' => 1]);
        $state = new SourceStateRepository($this->db);

        $this->assertSame([$id], $state->due(), 'never scanned: once, to learn its shows');

        $this->db->table('external_sources')->where('id', $id)->update(['last_scan_at' => '2026-12-09 10:00:00', 'next_scan_at' => '2026-12-09 10:00:01']);
        $this->assertSame([], $state->due(), 'nobody follows a show of it');

        $this->db->table('external_items')->insert(['source_id' => $id, 'kind' => 'episode', 'external_key' => 'k', 'name' => 'Ember', 'season_number' => 1, 'episode_number' => 1, 'canonical_url' => 'https://example.org/ember-episodul-1/']);
        $this->db->table('tracked_series')->insert(['name' => 'Ember', 'search_name' => 'ember']);
        $series = (int) $this->db->insertID();
        $this->db->table('users')->insert(['username' => 'x']);
        $this->db->table('profiles')->insert(['user_id' => (int) $this->db->insertID(), 'name' => 'P', 'avatar' => 'a']);
        $this->db->table('series_follows')->insert(['profile_id' => (int) $this->db->insertID(), 'series_id' => $series]);

        $this->assertSame([$id], $state->due());
    }
}
