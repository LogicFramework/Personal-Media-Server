<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Config\Encryption;
use Config\Services;
use Modules\Admin\Services\TmdbSetup;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\AuthenticationException;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Services\TmdbTokenStore;

/**
 * The TMDB token typed on the setup page: checked, kept encrypted, never shown.
 *
 * @internal
 */
final class TmdbSetupTest extends AdminTestCase
{
    private const TOKEN = 'eyJhbGciOiJIUzI1NiJ9.eyJhdWQiOiJ4In0.signature-of-the-token';

    private ?\Throwable $refusal = null;

    protected function freshServices(): void
    {
        parent::freshServices();
        config(Encryption::class)->key = str_repeat('k', 32);
        config(Metadata::class)->tmdbToken = '';

        foreach (['encrypter', 'tmdbSetup'] as $name) {
            Services::resetSingle($name);
        }

        Services::injectMock('tmdbSetup', new TmdbSetup(service('auditLog'), function (): void {
            if ($this->refusal !== null) {
                throw $this->refusal;
            }
        }));
    }

    public function testAnAcceptedTokenIsStoredEncryptedAndNeverShown(): void
    {
        $this->watchAs($this->admin);

        $this->confirmed('admin/setup/tmdb', ['tmdb_token' => self::TOKEN]);

        $this->assertSame(lang('Admin.setup.tmdb.saved'), $this->flashed('message'));
        $this->assertSame(self::TOKEN, TmdbTokenStore::read());
        $this->assertSame(self::TOKEN, config(Metadata::class)->token());
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($this->db->table('settings')->get()->getResultArray()));
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($this->audited('settings.changed')));
        $this->assertStringNotContainsString(self::TOKEN, $this->body('admin/setup'));

        $this->confirmed('admin/setup/tmdb/remove');
        $this->assertSame('', TmdbTokenStore::read());
    }

    public function testATokenThatCannotBeUsedIsNotStored(): void
    {
        $this->watchAs($this->admin);

        $this->confirmed('admin/setup/tmdb', ['tmdb_token' => 'short']);
        $this->assertSame(lang('Admin.setup.tmdb.format'), $this->flashed('error'));

        foreach (
            [
            'rejected'    => new AuthenticationException('no'),
            'unreachable' => new ProviderUnavailableException('down'),
            ] as $message => $refusal
        ) {
            $this->refusal = $refusal;
            $this->confirmed('admin/setup/tmdb', ['tmdb_token' => self::TOKEN]);
            $this->assertSame(lang('Admin.setup.tmdb.' . $message), $this->flashed('error'));
        }

        $this->assertSame('', TmdbTokenStore::read());
    }

    public function testTheTokenOfTheServerConfigurationWins(): void
    {
        TmdbTokenStore::save(self::TOKEN);
        config(Metadata::class)->tmdbToken = 'from-the-environment';

        $this->assertSame('from-the-environment', config(Metadata::class)->token());
    }

    public function testMembersCannotSetTheToken(): void
    {
        $this->watchAs($this->ana);

        $this->assertSame(403, $this->confirmed('admin/setup/tmdb', ['tmdb_token' => self::TOKEN])->response()->getStatusCode());
        $this->assertSame('', TmdbTokenStore::read());
    }
}
