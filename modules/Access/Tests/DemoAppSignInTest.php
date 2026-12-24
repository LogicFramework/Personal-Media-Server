<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use App\Support\Demo;
use CodeIgniter\Shield\Entities\User;
use Config\Services;
use Modules\Access\Tests\Support\DemoTestCase;
use Modules\Identity\Services\DeviceService;

/**
 * A phone app in the public demo (the store's reviewer uses one): it signs in with
 * the published password, renews and ends its credentials, and changes nothing.
 *
 * @internal
 */
final class DemoAppSignInTest extends DemoTestCase
{
    private User $visitors;

    protected function setUp(): void
    {
        parent::setUp();

        Services::resetSingle('attemptThrottle');

        $this->visitors = $this->demoAdmin();
        $this->demo();
    }

    public function testAnAppSignsInRenewsAndSignsOut(): void
    {
        $signedIn = $this->signInApp();

        $this->assertSame('full', $signedIn['device']['scope']);
        $this->bearer($signedIn['access_token'], 'GET', 'api/v1/me')->assertStatus(200);

        $renewed = $this->anonymous('POST', 'api/v1/auth/refresh', ['refresh_token' => $signedIn['refresh_token']]);
        $renewed->assertStatus(200);
        $token = $this->json($renewed)['access_token'];

        $this->assertProblem($this->bearer($token, 'PATCH', 'api/v1/me', ['name' => 'Someone else']), 403, 'demo_mode');
        $this->bearer($token, 'POST', 'api/v1/auth/logout')->assertStatus(204);
        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/me'), 401, 'unauthenticated');
    }

    public function testTheSharedAccountKeepsABoundedNumberOfDevices(): void
    {
        $idle = $this->signInApp()['device']['id'];
        $used = $this->signInApp()['device']['id'];
        // The first one has not been heard of for a while, and the account is full.
        $this->lastUsed($idle, '-1 hour');
        $this->fill((int) $this->visitors->id, DeviceService::DEMO_DEVICES - 2);

        $newest = $this->signInApp()['device']['id'];

        $this->assertSame(DeviceService::DEMO_DEVICES, $this->devicesOf((int) $this->visitors->id));
        $this->assertSame([$used, $newest], $this->existing([$idle, $used, $newest]));
    }

    public function testWithDemoOffNoDeviceIsRemoved(): void
    {
        $this->demo(false);
        $this->fill((int) $this->visitors->id, DeviceService::DEMO_DEVICES);

        $this->signInApp();

        $this->assertSame(DeviceService::DEMO_DEVICES + 1, $this->devicesOf((int) $this->visitors->id));
    }

    /** @return array<string, mixed> */
    private function signInApp(): array
    {
        $response = $this->anonymous('POST', 'api/v1/auth/password', [
            'username' => Demo::USERNAME,
            'password' => self::PASSWORD,
            'client'   => ['kind' => 'app', 'name' => 'Phone', 'platform' => 'android'],
        ]);
        $response->assertStatus(200);

        return $this->json($response);
    }

    private function lastUsed(int $deviceId, string $when): void
    {
        db_connect()->query(
            'UPDATE auth_identities SET last_used_at = datetime(\'now\', ?) WHERE id = (SELECT identity_id FROM devices WHERE id = ?)',
            [$when, $deviceId],
        );
    }

    /** As many devices as asked for, in use a minute ago, written in two statements. */
    private function fill(int $userId, int $count): void
    {
        db_connect()->query(
            'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ?)
             INSERT INTO auth_identities (user_id, type, name, secret, last_used_at, created_at, updated_at)
             SELECT ?, \'access_token\', \'Filler\', \'filler-\' || i, datetime(\'now\', \'-1 minute\'), datetime(\'now\'), datetime(\'now\') FROM n',
            [$count, $userId],
        );
        db_connect()->query(
            'INSERT INTO devices (user_id, identity_id, name, platform, scope, created_at)
             SELECT user_id, id, \'Filler\', \'android\', \'full\', ? FROM auth_identities WHERE user_id = ? AND name = \'Filler\'',
            [time(), $userId],
        );
    }

    private function devicesOf(int $userId): int
    {
        return db_connect()->table('devices')->where('user_id', $userId)->countAllResults();
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int> those still there, in the order given
     */
    private function existing(array $ids): array
    {
        return array_values(array_filter(
            $ids,
            static fn (int $id): bool => db_connect()->table('devices')->where('id', $id)->countAllResults() === 1,
        ));
    }
}
