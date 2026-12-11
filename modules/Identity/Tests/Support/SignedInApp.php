<?php

declare(strict_types=1);

namespace Modules\Identity\Tests\Support;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * An app signed in on a device, with a profile selected, for a subclass of
 * IdentityTestCase.
 */
trait SignedInApp
{
    use SendsDeviceRequests;

    /** The token of a new device of this account, with its first profile selected. */
    protected function app(User $account, string $platform = 'android'): string
    {
        $token = service('devices')->create($account, 'Phone', $platform, false, '10.0.0.7')->token;
        $this->freshServices();
        // It keeps the "sessions ended" time of the previous test's database.
        Services::resetSingle('settings');

        $profile = service('profiles')->list($account)[0]->id;
        $this->bearer($token, 'POST', "api/v1/profiles/{$profile}/select", [])->assertStatus(200);

        return $token;
    }

    protected function confirm(string $token): void
    {
        $this->bearer($token, 'POST', 'api/v1/auth/confirm', ['password' => self::PASSWORD])->assertStatus(204);
    }

    protected function assertProblem(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status);
        $this->assertSame($code, $this->json($response)['code']);
    }
}
