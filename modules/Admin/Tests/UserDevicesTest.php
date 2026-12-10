<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Config\Services;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Identity\Services\IssuedDevice;

/**
 * An administrator sees and removes the devices of an account.
 *
 * @internal
 */
final class UserDevicesTest extends AdminTestCase
{
    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('devices');
    }

    public function testAdministratorRemovesADeviceWithPasswordConfirmation(): void
    {
        $issued = $this->device();
        $ana    = (int) $this->ana->id;
        $path   = "admin/users/{$ana}/devices/{$issued->device->id}/delete";
        $this->watchAs($this->admin);

        $page = $this->body("admin/users/{$ana}");
        $this->assertStringContainsString('&lt;u&gt;Phone&lt;/u&gt;', $page);
        $this->assertStringNotContainsString('<u>Phone</u>', $page);
        $this->assertStringContainsString('action="/' . $path . '"', $page);

        $this->submit($path);
        $this->assertSame(lang('Identity.error.confirmationRequired'), $this->flashed('error'));
        $this->submit($path, ['password' => 'wrong-password']);
        $this->assertSame(lang('Identity.error.invalidPassword'), $this->flashed('error'));
        $this->seeInDatabase('devices', ['id' => $issued->device->id]);

        $this->confirmed($path)->assertRedirectTo(site_url("admin/users/{$ana}"));

        $this->assertSame(lang('Identity.devices.removed'), $this->flashed('message'));
        $this->dontSeeInDatabase('devices', ['id' => $issued->device->id]);
        $this->assertNull(service('devices')->authenticate($issued->token));
        $revoked = $this->audited('device.revoked');
        $this->assertSame($ana, (int) $revoked[0]['user_id']);
        $this->assertSame((int) $this->admin->id, json_decode($revoked[0]['context'], true)['by']);
    }

    public function testADeviceOfAnotherAccountIsNotFound(): void
    {
        $issued = $this->device();
        $this->watchAs($this->admin);

        try {
            $this->confirmed("admin/users/{$this->bob->id}/devices/{$issued->device->id}/delete");
            $this->fail('The device was found under another account.');
        } catch (PageNotFoundException) {
        }

        $this->seeInDatabase('devices', ['id' => $issued->device->id]);
    }

    public function testAMemberIsRefused(): void
    {
        $issued = $this->device();
        $this->watchAs($this->bob);

        $this->confirmed("admin/users/{$this->ana->id}/devices/{$issued->device->id}/delete")->assertStatus(403);

        $this->seeInDatabase('devices', ['id' => $issued->device->id]);
    }

    private function device(): IssuedDevice
    {
        $issued = service('devices')->create($this->ana, '<u>Phone</u>', 'android', false, null);
        $this->freshServices();

        return $issued;
    }
}
