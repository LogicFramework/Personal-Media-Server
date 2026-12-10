<?php

declare(strict_types=1);

namespace Modules\Identity\Tests\Support;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Identity\Services\IssuedDevice;

/**
 * Requests of apps and televisions, which carry a device token instead of a
 * browser session.
 */
abstract class DeviceTestCase extends IdentityTestCase
{
    use SendsDeviceRequests;

    protected function assertProblem(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status);
        $this->assertSame($code, $this->json($response)['code']);
    }

    protected function issue(User $account, string $platform = 'android', string $name = 'Phone'): IssuedDevice
    {
        $issued = service('devices')->create($account, $name, $platform, false, '10.0.0.7');
        $this->freshServices();

        return $issued;
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        // It keeps the "sessions ended" time of the previous test's database.
        Services::resetSingle('settings');
    }
}
