<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IssuedDevice;
use Modules\Identity\Services\Pairing;
use Modules\Identity\Services\PairingState;
use Modules\Identity\Tests\Support\DeviceTestCase;

/**
 * Approving a television's code and managing one's own devices in the browser.
 *
 * @internal
 */
final class PairPageTest extends DeviceTestCase
{
    private const ADDRESS = '10.0.0.20';

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ana = $this->createAccount('ana');
        // Only administrators sign in with a password; the page that remembers the way is the same for all.
        $this->createAccount('boss', AccountService::ROLE_ADMIN);
    }

    public function testApproveFromTheBrowser(): void
    {
        $pairing = $this->start('<b>Den</b>');
        $this->actingAs($this->ana);

        $page = $this->body($this->visit('pair?code=' . $pairing->userCode));

        $this->assertStringContainsString('&lt;b&gt;Den&lt;/b&gt;', $page);
        $this->assertStringNotContainsString('<b>Den</b>', $page);
        $this->assertStringContainsString(lang('Identity.platforms.webos'), $page);
        $this->assertStringContainsString(esc(lang('Identity.pair.warning', ['ana'])), $page);
        $this->assertStringContainsString('value="approve"', $page);
        $this->assertStringContainsString('value="deny"', $page);
        // Looking decides nothing.
        $this->assertSame(PairingState::Pending, $this->redeem($pairing));

        $response = $this->submit('pair', ['code' => $pairing->userCode, 'action' => 'approve']);

        // The code stays out of the address that follows.
        $this->assertSame(site_url('pair'), $response->getRedirectUrl());
        $this->assertSame(lang('Identity.pair.approved'), $this->session['message']);
        $issued = $this->redeem($pairing);
        $this->assertInstanceOf(IssuedDevice::class, $issued);
        $this->assertSame((int) $this->ana->id, $issued->device->userId);
    }

    public function testRefuseFromTheBrowser(): void
    {
        $pairing = $this->start();
        $this->actingAs($this->ana);

        $this->submit('pair', ['code' => $pairing->userCode, 'action' => 'deny']);

        $this->assertSame(lang('Identity.pair.denied'), $this->session['message']);
        $this->assertSame(PairingState::Denied, $this->redeem($pairing));
    }

    public function testOnlyApproveOrDenyDecides(): void
    {
        $pairing = $this->start();
        $this->actingAs($this->ana);

        $this->submit('pair', ['code' => $pairing->userCode, 'action' => 'yes']);

        $this->assertSame(PairingState::Pending, $this->redeem($pairing));
    }

    public function testTheCodeCanBeTyped(): void
    {
        $this->actingAs($this->ana);

        $page = $this->body($this->visit('pair'));

        $this->assertStringContainsString('action="/pair"', $page);
        $this->assertStringContainsString('name="code"', $page);
        $this->assertStringNotContainsString('value="approve"', $page);
    }

    public function testAWrongCodeShowsNoApproval(): void
    {
        $this->actingAs($this->ana);

        $page = $this->body($this->visit('pair?code=BBBB-BBBB'));

        $this->assertStringContainsString(esc(lang('Identity.pair.unknown')), $page);
        $this->assertStringNotContainsString('value="approve"', $page);

        $this->submit('pair', ['code' => 'BBBB-BBBB', 'action' => 'approve']);
        $this->assertSame(lang('Identity.pair.unknown'), $this->session['error']);
    }

    public function testACodeThatIsNotTextIsNoCode(): void
    {
        $this->actingAs($this->ana);

        $page = $this->body($this->visit('pair?code=%FF'));

        $this->assertStringContainsString('name="code"', $page);
        $this->assertStringNotContainsString('role="alert"', $page);
    }

    public function testTooManyWrongCodesAreExplained(): void
    {
        $pairing = $this->start();
        $this->actingAs($this->ana);

        for ($i = 0; $i < config('Identity')->wrongUserCodesPerAccount; $i++) {
            $this->visit('pair?code=BBBB-BBBB');
        }

        $page = $this->body($this->visit('pair?code=' . $pairing->userCode));
        $this->assertStringContainsString('role="alert"', $page);
        $this->assertStringNotContainsString('value="approve"', $page);

        $response = $this->submit('pair', ['code' => $pairing->userCode, 'action' => 'approve']);
        $this->assertSame(site_url('pair'), $response->getRedirectUrl());
        $this->assertNotSame('', $this->session['error'] ?? '');
        $this->assertSame(PairingState::Pending, $this->redeem($pairing));
    }

    public function testNoProfileSelectionIsNeeded(): void
    {
        $pairing = $this->start();
        $this->actingAs($this->ana);

        $this->visit('pair')->assertStatus(200);
        $this->submit('pair', ['code' => $pairing->userCode, 'action' => 'approve']);

        $this->assertInstanceOf(IssuedDevice::class, $this->redeem($pairing));
    }

    public function testPostNeedsCsrf(): void
    {
        $pairing = $this->start();
        $this->actingAs($this->ana);

        try {
            $this->send('POST', 'pair', ['code' => $pairing->userCode, 'action' => 'approve']);
            $this->fail('A form without a CSRF token was accepted.');
        } catch (SecurityException) {
        }

        $this->assertSame(PairingState::Pending, $this->redeem($pairing));
    }

    public function testSignedOutVisitReturnsToPairAfterSignIn(): void
    {
        $this->assertSame(site_url('login'), $this->visit('pair?code=BCDF-GHJK')->getRedirectUrl());

        // A mistyped password does not lose the way.
        $this->submit('login/password', ['username' => 'boss', 'password' => 'wrong-password']);

        $this->assertSame(site_url('pair?code=BCDF-GHJK'), $this->signIn()->getRedirectUrl());

        // Used once.
        $this->session = [];
        $this->assertSame(site_url('/'), $this->signIn()->getRedirectUrl());
    }

    public function testOnlyPairIsRememberedAndOnlyAWellFormedCode(): void
    {
        // The address a television shows has no code.
        $this->visit('pair');
        $this->assertSame(site_url('pair'), $this->signIn()->getRedirectUrl());

        // As people type it.
        $this->session = [];
        $this->visit('pair?code=bcdf+ghjk');
        $this->assertSame(site_url('pair?code=BCDF-GHJK'), $this->signIn()->getRedirectUrl());

        // Anything else is not carried along.
        foreach (['https%3A%2F%2Fevil.example', 'AAAA-AAAA', 'BCDF-GHJK-L', 'BCDF-GHJK%0A%26next%3Dx'] as $code) {
            $this->session = [];
            $this->visit('pair?code=' . $code);
            $this->assertSame(site_url('pair'), $this->signIn()->getRedirectUrl(), $code);
        }

        // No other page is remembered, nor a form that was posted.
        $this->session = [];
        $this->visit('account?code=BCDF-GHJK');
        $this->submit('pair', ['code' => 'BCDF-GHJK', 'action' => 'approve']);
        $this->assertSame(site_url('/'), $this->signIn()->getRedirectUrl());
    }

    public function testTheDebugToolbarNeverSeesThePairPage(): void
    {
        $this->assertContains('pair', config('Filters')->globals['after']['toolbar']['except']);
    }

    public function testAccountPageListsAndRemovesItsDevices(): void
    {
        $mine   = $this->issue($this->ana, 'webos', '<i>Den TV</i>');
        $theirs = $this->issue($this->createAccount('bob'), 'android', 'Bob phone');
        $this->actingAs($this->ana);

        $page = $this->body($this->visit('account'));

        $this->assertStringContainsString('&lt;i&gt;Den TV&lt;/i&gt;', $page);
        $this->assertStringNotContainsString('<i>Den TV</i>', $page);
        $this->assertStringContainsString('action="/account/devices/' . $mine->device->id . '/delete"', $page);
        $this->assertStringContainsString(lang('Identity.devices.scopes.view'), $page);
        $this->assertStringNotContainsString('Bob phone', $page);

        // Another account's device stays.
        $this->submit('account/devices/' . $theirs->device->id . '/delete');
        $this->assertSame(lang('Identity.error.deviceNotFound'), $this->session['error']);
        $this->seeInDatabase('devices', ['id' => $theirs->device->id]);

        $response = $this->submit('account/devices/' . $mine->device->id . '/delete');

        $this->assertSame(site_url('account'), $response->getRedirectUrl());
        $this->assertSame(lang('Identity.devices.removed'), $this->session['message']);
        $this->dontSeeInDatabase('devices', ['id' => $mine->device->id]);
        $this->seeInDatabase('audit_events', ['event' => 'device.revoked', 'user_id' => $this->ana->id]);
        $this->assertStringContainsString(lang('Identity.devices.none'), $this->body($this->visit('account')));
    }

    public function testATokenOpensNoWebPage(): void
    {
        $issued = $this->issue($this->ana);

        $this->assertSame(site_url('login'), $this->bearer($issued->token, 'GET', 'pair')->getRedirectUrl());
        $this->assertSame(site_url('login'), $this->bearer($issued->token, 'GET', 'account')->getRedirectUrl());
    }

    public function testThePagesAreInRomanianToo(): void
    {
        $pairing = $this->start();
        $this->issue($this->ana, 'webos', 'TV');
        service('profiles')->update($this->ana, ['locale' => 'ro']);
        $this->actingAs($this->ana);

        $pair = $this->body($this->visit('pair?code=' . $pairing->userCode));
        $this->assertStringContainsString('<html lang="ro"', $pair);
        $this->assertStringContainsString(esc(lang('Identity.pair.warning', ['ana'], 'ro')), $pair);
        $this->assertStringNotContainsString('Identity.', $pair);

        $account = $this->body($this->visit('account'));
        $this->assertStringContainsString(esc(lang('Identity.devices.title', [], 'ro')), $account);
        $this->assertStringContainsString(esc(lang('Identity.devices.scopes.view', [], 'ro')), $account);
        $this->assertStringNotContainsString('Identity.', $account);
    }

    private function start(string $name = 'Living room'): Pairing
    {
        return service('pairing')->start($name, 'webos', self::ADDRESS);
    }

    private function redeem(Pairing $pairing): IssuedDevice|PairingState
    {
        return service('pairing')->redeem($pairing->deviceCode, self::ADDRESS);
    }

    private function signIn(): TestResponse
    {
        return $this->submit('login/password', ['username' => 'boss', 'password' => self::PASSWORD]);
    }

    private function body(TestResponse $response): string
    {
        $response->assertStatus(200);

        return (string) $response->response()->getBody();
    }
}
