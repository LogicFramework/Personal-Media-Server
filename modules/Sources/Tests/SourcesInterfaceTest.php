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
 * while it is off; every change needs the password and leaves an audit entry.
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
        $this->assertSame(403, $this->confirmed('admin/sources', ['name' => 'X', 'base_url' => 'https://x.example', 'terms' => '1'])->response()->getStatusCode());
        $this->assertSame(0, $this->db->table('external_sources')->countAllResults());

        $this->watchAs($this->admin);
        $this->assertStringContainsString('/admin/sources', html_entity_decode($this->body('admin')));
        $this->body('admin/sources');
        $this->body('admin/sources/ai');
    }

    public function testASourceNeedsTheTermsAndThePasswordAndIsAudited(): void
    {
        $this->enable();
        $this->watchAs($this->admin);
        $fields = ['base_url' => 'https://feeds.example.org', 'terms' => '1'];

        $this->confirmed('admin/sources', ['terms' => '0'] + $fields);
        $this->submit('admin/sources', $fields);
        $this->confirmed('admin/sources', ['password' => 'wrong'] + $fields);
        $this->assertSame(0, $this->db->table('external_sources')->countAllResults());

        $this->confirmed('admin/sources', $fields);
        $row = $this->db->table('external_sources')->get()->getRowArray();
        $this->assertNotNull($row);
        // The name is the host's, and confirming the terms is what switches it on.
        $this->assertSame('feeds.example.org', $row['name']);
        $this->assertTrue(in_array($row['enabled'], [true, 't', '1', 1], true));
        $this->assertSame(360, (int) $row['scan_interval_minutes']);
        $this->assertCount(1, $this->audited('sources.created'));

        $this->body('admin/sources/' . $row['id']);
    }

    public function testASourceAddressOffTheAllowedHostsIsRefused(): void
    {
        $this->enable();
        $this->watchAs($this->admin);
        $this->confirmed('admin/sources', ['name' => 'Example', 'base_url' => 'https://feeds.example.org', 'terms' => '1']);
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
