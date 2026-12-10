<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\TestResponse;
use Modules\Identity\Services\IssuedDevice;
use Modules\Identity\Tests\Support\SendsDeviceRequests;
use Modules\Playback\Services\WebSession;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * Playback by apps and televisions, which have a device token instead of cookies.
 *
 * @internal
 */
final class DeviceGrantTest extends SessionTestCase
{
    use SendsDeviceRequests;

    private int $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = $this->mediaFile('a.mp4');
    }

    public function testADevicePlaysWithItsToken(): void
    {
        $phone    = $this->device('Phone');
        $response = $this->playOn($phone);

        $response->assertStatus(201);
        $this->assertSame([], $response->response()->getCookies());
        $this->assertSame([], $this->tokenSession);

        $started = $this->json($response);
        $this->assertSame(
            WebSession::ofDevice($phone->device->id),
            $this->sessionRow($started['id'])['web_session_hash'],
        );
        $this->assertServed($started['url']);
    }

    public function testRevokingADeviceStopsItsStreamsOnly(): void
    {
        $this->watchAs($this->ana);
        $browser = $this->started($this->file)['url'];

        $phone       = $this->device('Phone');
        $tablet      = $this->device('Tablet');
        $phoneStream = $this->json($this->playOn($phone))['url'];
        $other       = $this->json($this->playOn($tablet))['url'];

        $this->assertServed($phoneStream);

        $this->assertTrue(service('devices')->revoke((int) $this->ana->id, $phone->device->id));

        $this->assertRefused($phoneStream);
        $this->assertServed($other);
        $this->assertServed($browser);
    }

    /** A device of Ana with her profile selected. */
    private function device(string $name): IssuedDevice
    {
        $issued = service('devices')->create($this->ana, $name, 'android', false, '10.0.0.7');
        $this->freshServices();

        $profile = $this->profiles[(int) $this->ana->id]->id;
        $this->bearer($issued->token, 'POST', "api/v1/profiles/{$profile}/select")->assertStatus(200);

        return $issued;
    }

    private function playOn(IssuedDevice $device): TestResponse
    {
        return $this->bearer($device->token, 'POST', 'api/v1/playback', [
            'media_file_id' => $this->file,
            'capabilities'  => self::BROWSER,
        ]);
    }
}
