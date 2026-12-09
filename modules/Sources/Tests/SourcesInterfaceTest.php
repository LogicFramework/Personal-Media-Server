<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Events\Events;
use Config\Encryption;
use Config\Services;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Sources\Config\Sources;
use Modules\Sources\Repositories\SourceCatalog;

/**
 * T9.11: the administration and profile pages of the module. Nothing is visible
 * while it is off; every change leaves an audit entry, and the ones about downloads and AI keys need the password.
 *
 * @internal
 */
final class SourcesInterfaceTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Feature requests do not load the modules' event listeners; the application does at boot.
        Events::initialize();

        $config      = new Encryption();
        $config->key = str_repeat('k', 32);
        Services::injectMock('encrypter', Services::encrypter($config, false));
    }

    protected function tearDown(): void
    {
        config(Sources::class)->enabled = false;
        Services::resetSingle('routes');
        Services::resetSingle('router');

        parent::tearDown();
    }

    public function testDisabledNoPageEntryOrMenuLinkExists(): void
    {
        $this->watchAs($this->admin);

        $this->assertStringNotContainsString('/admin/sources', $this->body('admin'));
        $this->assertStringNotContainsString('/following', $this->body('libraries'));
    }

    public function testDisabledTheAdministrationPageIsNotFound(): void
    {
        $this->watchAs($this->admin);
        $this->expectException(PageNotFoundException::class);

        $this->visit('admin/sources');
    }

    public function testDisabledTheFollowingPageIsNotFound(): void
    {
        $this->watchAs($this->ana);
        $this->expectException(PageNotFoundException::class);

        $this->visit('following');
    }

    public function testEnabledOnlyAdministratorsManageSources(): void
    {
        $this->enable();

        $this->watchAs($this->ana);
        foreach (['admin/sources', 'admin/sources/ai'] as $path) {
            $this->assertSame(403, $this->visit($path)->response()->getStatusCode(), $path);
        }
        $this->assertSame(403, $this->confirmed('admin/sources', ['base_url' => 'https://x.example'])->response()->getStatusCode());
        $this->assertSame(0, $this->db->table('external_sources')->countAllResults());

        $this->watchAs($this->admin);
        $this->assertStringContainsString('/admin/sources', html_entity_decode($this->body('admin')));
        $this->body('admin/sources');
        $this->body('admin/sources/ai');
    }

    public function testASourceIsAddedFromItsAddressAndIsAudited(): void
    {
        $this->enable();
        $this->watchAs($this->admin);
        $fields = ['base_url' => 'https://feeds.example.org'];

        // Adding a source asks for no password and no confirmation.
        $this->submit('admin/sources', $fields);
        $row = $this->db->table('external_sources')->get()->getRowArray();
        $this->assertNotNull($row);
        // The name is the host's, and adding it switches it on.
        $this->assertSame('feeds.example.org', $row['name']);
        $this->assertTrue(in_array($row['enabled'], [true, 't', '1', 1], true));
        $this->assertSame(360, (int) $row['scan_interval_minutes']);
        $this->assertCount(1, $this->audited('sources.created'));

        $this->body('admin/sources/' . $row['id']);
    }

    public function testASourceIsDeletedOnlyWhenConfirmedAndWithItsItems(): void
    {
        $this->enable();
        $this->watchAs($this->admin);
        $this->submit('admin/sources', ['base_url' => 'https://gone.example.org']);
        $id = (int) $this->db->table('external_sources')->get()->getRowArray()['id'];
        $this->db->table('external_items')->insert(['source_id' => $id, 'kind' => 'episode', 'external_key' => 'k', 'name' => 'Ember', 'season_number' => 1, 'episode_number' => 1, 'canonical_url' => 'https://gone.example.org/ember-episodul-1/']);

        $this->submit("admin/sources/{$id}/delete", []);
        $this->assertSame(1, $this->db->table('external_sources')->countAllResults(), 'not without the confirmation');

        $this->submit("admin/sources/{$id}/delete", ['confirm' => '1']);
        $this->assertSame(0, $this->db->table('external_sources')->countAllResults());
        $this->assertSame(0, $this->db->table('external_items')->countAllResults());
        $this->assertCount(1, $this->audited('sources.deleted'));
    }

    public function testASourceAddressOffTheAllowedHostsIsRefused(): void
    {
        $this->enable();
        $this->watchAs($this->admin);
        $this->confirmed('admin/sources', ['base_url' => 'https://feeds.example.org']);
        $id = (int) $this->db->table('external_sources')->get()->getRowArray()['id'];

        $this->confirmed('admin/sources/' . $id, ['name' => 'Example', 'interval' => '720', 'feeds' => 'https://elsewhere.example.net/feed']);

        $this->assertSame([], $this->audited('sources.updated'));

        $this->confirmed('admin/sources/' . $id, ['name' => 'Example', 'interval' => '720', 'feeds' => 'https://feeds.example.org/feed', 'enabled' => '1']);
        $this->assertCount(1, $this->audited('sources.updated'));
    }

    public function testDownloadsAreAuthorizedWithThePasswordAndAnAuditEntry(): void
    {
        $this->enable();
        $this->watchAs($this->admin);
        $id = (new SourceCatalog($this->db))->create('Example', 'https://feeds.example.org', [], 720, (int) $this->admin->id);

        $this->submit("admin/sources/{$id}/downloads/authorize", ['basis' => 'licence', 'download_hosts' => 'files.example.org']);
        $this->assertSame([], $this->audited('sources.download_authorized'));

        $this->confirmed("admin/sources/{$id}/downloads/authorize", ['basis' => 'licence', 'download_hosts' => 'files.example.org']);
        $this->assertCount(1, $this->audited('sources.download_authorized'));

        $this->confirmed("admin/sources/{$id}/downloads/revoke");
        $this->assertCount(1, $this->audited('sources.download_revoked'));
    }

    public function testAProviderKeyIsNeverShownOrLogged(): void
    {
        $this->enable();
        $this->watchAs($this->admin);
        $secret = 'sk-test-secret-value-123456';

        $this->confirmed('admin/sources/ai/providers', ['kind' => 'openai', 'label' => 'Main', 'model' => 'gpt-test', 'api_key' => $secret]);
        $this->assertSame(1, $this->db->table('ai_providers')->countAllResults());

        $this->assertStringNotContainsString($secret, $this->body('admin/sources/ai'));
        $this->assertStringContainsString('Key stored', $this->body('admin/sources/ai'));
        $this->assertStringNotContainsString($secret, json_encode($this->audited('sources.provider_added'), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($secret, (string) $this->db->table('ai_providers')->get()->getRowArray()['api_key_encrypted']);
    }

    public function testLimitsNeedThePassword(): void
    {
        $this->enable();
        $this->watchAs($this->admin);
        $fields = ['aiMonthlyBudget' => '5', 'aiMonthlyRequests' => '100', 'aiMonthlyTokens' => '1000', 'aiRequestsPerSourcePerDay' => '3', 'aiMaxInputTokens' => '2000', 'aiMaxOutputTokens' => '500'];

        $this->submit('admin/sources/ai/limits', $fields);
        $this->assertSame([], $this->audited('sources.limits_changed'));

        $this->confirmed('admin/sources/ai/limits', $fields);
        $this->assertCount(1, $this->audited('sources.limits_changed'));
    }

    public function testFollowingIsPerProfile(): void
    {
        $this->enable();

        $this->watchAs($this->ana);
        $this->assertStringContainsString('/following', html_entity_decode($this->body('libraries')));
        $this->submit('following', ['name' => 'Night Shift']);
        $this->assertStringContainsString('Night Shift', $this->body('following'));

        $this->watchAs($this->admin);
        $this->assertStringNotContainsString('Night Shift', $this->body('following'));
    }

    public function testAFollowedShowIsListedWithTheShowsUntilItIsUnfollowed(): void
    {
        $this->enable();
        $this->watchAs($this->ana);

        $this->submit('following', ['name' => 'Night Shift', 'return' => '/shows']);
        $page = $this->body('shows');
        $this->assertStringContainsString('Night Shift', $page);
        $this->assertStringContainsString('From a source', $page);

        $id = (int) $this->db->table('tracked_series')->get()->getRowArray()['id'];
        $this->submit("following/{$id}/unfollow", ['return' => '/shows']);
        $this->assertStringNotContainsString('Night Shift', $this->body('shows'));
    }

    public function testAnEpisodeIsPlayedInASandboxedFrameOnlyForWhoFollowsTheShow(): void
    {
        $this->enable();
        $this->watchAs($this->ana);
        $this->submit('following', ['name' => 'Night Shift']);
        $id = (int) $this->db->table('tracked_series')->get()->getRowArray()['id'];
        $this->db->table('external_sources')->insert(['name' => 'Example', 'base_url' => 'https://example.org/']);
        $this->db->table('external_items')->insert([
            'source_id' => (int) $this->db->insertID(), 'kind' => 'episode', 'external_key' => 'k', 'name' => 'Night Shift',
            'season_number' => 1, 'episode_number' => 2, 'canonical_url' => 'https://player.example.org/night-shift-2/',
        ]);
        service('sourceTracking')->refreshAll();

        $page = html_entity_decode($this->body("following/{$id}/watch/1/2"));
        $this->assertStringContainsString('<iframe src="https://player.example.org/night-shift-2/"', $page);
        $this->assertStringContainsString('sandbox="allow-scripts allow-same-origin allow-presentation allow-forms"', $page);
        $this->assertStringNotContainsString('allow-popups', $page);

        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->body("following/{$id}/watch/1/9");
    }

    public function testAnAdministratorQueuesAPastedFileAddressForAnEpisode(): void
    {
        $this->enable();
        config(Sources::class)->downloadsEnabled = true;
        $this->watchAs($this->admin);
        $this->submit('following', ['name' => 'Night Shift']);
        $id = (int) $this->db->table('tracked_series')->get()->getRowArray()['id'];
        $this->db->table('external_sources')->insert(['name' => 'Example', 'base_url' => 'https://example.org/']);
        $source = (int) $this->db->insertID();
        $this->db->table('external_items')->insert(['source_id' => $source, 'kind' => 'episode', 'external_key' => 'k', 'name' => 'Night Shift', 'season_number' => 1, 'episode_number' => 2, 'canonical_url' => 'https://player.example.org/ns2/']);
        service('sourceTracking')->refreshAll();

        $this->submit("following/{$id}/download/1/2", ['url' => 'http://files.example.org/a.mp4']);
        $this->assertSame(0, $this->db->table('download_tasks')->countAllResults(), 'https only');

        $this->submit("following/{$id}/download/1/2", ['url' => 'https://files.example.org/a.mp4']);
        $task = $this->db->table('download_tasks')->get()->getRowArray();
        $this->assertSame('queued', $task['status']);
        $this->assertSame('https://files.example.org/a.mp4', $task['url']);
        $terms = (new \Modules\Sources\Repositories\SourceRepository($this->db))->downloadTerms($source);
        $this->assertSame(['files.example.org'], $terms['hosts']);
        $this->assertCount(1, $this->audited('sources.download_link'));

        config(Sources::class)->downloadsEnabled = false;
    }

    public function testTheTextsExistInBothLanguages(): void
    {
        $en = require __DIR__ . '/../Language/en/Sources.php';
        $ro = require __DIR__ . '/../Language/ro/Sources.php';
        $flat = static function (array $tree, string $prefix = '') use (&$flat): array {
            $keys = [];
            foreach ($tree as $key => $value) {
                is_array($value) ? $keys = [...$keys, ...$flat($value, "{$prefix}{$key}.")] : $keys[] = "{$prefix}{$key}";
            }

            return $keys;
        };

        $this->assertSame($flat($en), $flat($ro));
    }

    private function enable(): void
    {
        config(Sources::class)->enabled = true;
        Services::resetSingle('routes');
        Services::resetSingle('router');
        Services::routes()->loadRoutes();
    }
}
