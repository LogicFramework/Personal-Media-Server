<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use App\Support\Demo;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Pms;
use Config\Services;
use Modules\Access\Tests\Support\DemoTestCase;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\Actor;
use Modules\Library\Tests\Support\TemporaryDirectory;

/**
 * Televisions in the public demo: they connect by pairing code, play, and remove
 * themselves, and nothing they or a visitor do reaches another device.
 *
 * @internal
 */
final class DemoTvTest extends DemoTestCase
{
    private const CAPABILITIES = ['containers' => ['mp4'], 'video' => ['h264:high:5.1'], 'audio' => ['aac']];

    private User $visitors;

    private string $passwordBefore = '';

    private ?TemporaryDirectory $media = null;

    protected function setUp(): void
    {
        parent::setUp();

        // A shared one would keep the attempt counts of the test before.
        Services::resetSingle('attemptThrottle');

        $this->passwordBefore = config(Pms::class)->demoPassword;
        $this->visitors       = $this->demoAdmin();
        config(Pms::class)->demoPassword = self::PASSWORD;
        $this->demo();
    }

    protected function tearDown(): void
    {
        config(Pms::class)->demoPassword = $this->passwordBefore;
        $this->media?->remove();

        parent::tearDown();
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['libraries', 'libraryAccess', 'folderAccess', 'folderGrants', 'librarySharing', 'playableFiles', 'mediaDetails', 'jobQueue', 'auditLog', 'grants', 'playback', 'playbackAccess'] as $name) {
            Services::resetSingle($name);
        }
    }

    public function testPairingFromStartToSignOut(): void
    {
        $file = $this->withAFilm();

        $pairing = $this->startPairing();
        $address = 'pair?code=' . $pairing['user_code'];

        $this->visit($address)->assertRedirectTo(site_url('login'));
        $this->visit('login')->assertRedirectTo(site_url('login/password'));
        $this->submit('login/password', ['username' => Demo::USERNAME, 'password' => self::PASSWORD])
            ->assertRedirectTo(site_url($address));
        $this->visit($address)->assertStatus(200);

        $this->submit('pair', ['code' => $pairing['user_code'], 'action' => 'approve']);
        $this->assertSame(lang('Identity.pair.approved'), $_SESSION['message'] ?? null);

        $token = $this->collect($pairing);

        $this->bearer($token, 'GET', 'api/v1/me')->assertStatus(200);
        $playback = $this->bearer($token, 'POST', 'api/v1/playback', ['media_file_id' => $file, 'capabilities' => self::CAPABILITIES]);
        $playback->assertStatus(201);
        $this->assertSame('direct', $this->json($playback)['mode']);

        $this->bearer($token, 'POST', 'api/v1/auth/logout')->assertStatus(204);
        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/me'), 401, 'unauthenticated');
    }

    public function testATelevisionRemovesOnlyItself(): void
    {
        [$first, $firstId]   = $this->pairedTelevision('Kitchen');
        [$second, $secondId] = $this->pairedTelevision('Bedroom');

        $this->assertProblem($this->bearer($first, 'DELETE', 'api/v1/devices/' . $secondId), 403, 'demo_mode');
        $this->assertProblem($this->bearer($first, 'DELETE', 'api/v1/devices/999999'), 403, 'demo_mode');
        $this->bearer($second, 'GET', 'api/v1/me')->assertStatus(200);

        $this->actingAs($this->visitors);
        $this->assertProblem($this->api('DELETE', 'api/v1/devices/' . $firstId), 403, 'demo_mode');
        $this->bearer($first, 'GET', 'api/v1/me')->assertStatus(200);

        $this->bearer($first, 'DELETE', 'api/v1/devices/' . $firstId)->assertStatus(204);
        $this->assertProblem($this->bearer($first, 'GET', 'api/v1/me'), 401, 'unauthenticated');
        $this->bearer($second, 'GET', 'api/v1/me')->assertStatus(200);
    }

    /** Signing out is for the one that asks: the other visitors' and televisions stay. */
    public function testSigningOutLeavesTheOthersConnected(): void
    {
        [$first]  = $this->pairedTelevision('Kitchen');
        [$second] = $this->pairedTelevision('Bedroom');
        $this->actingAs($this->visitors);
        $stranger = $this->session;

        $this->actingAs($this->visitors);
        $this->api('POST', 'api/v1/auth/logout')->assertStatus(204);
        $this->bearer($first, 'POST', 'api/v1/auth/logout')->assertStatus(204);

        $this->bearer($second, 'GET', 'api/v1/me')->assertStatus(200);
        $this->session = $stranger;
        $this->visit('pair')->assertStatus(200);
    }

    public function testPasswordTokensStayRefused(): void
    {
        $credentials = ['username' => Demo::USERNAME, 'password' => self::PASSWORD, 'name' => 'Phone', 'platform' => 'android'];

        $this->assertProblem($this->anonymous('POST', 'api/v1/devices', $credentials), 403, 'demo_mode');
        $this->assertProblem($this->anonymous('POST', 'api/v1/auth/password', $credentials), 403, 'demo_mode');
    }

    public function testAPairedTelevisionCannotChangeAnything(): void
    {
        // A phone platform: it is the pairing code that makes the device view only.
        [$token] = $this->pairedTelevision('Kitchen', 'android');

        foreach (['watched', 'favorite'] as $mark) {
            $this->assertProblem($this->bearer($token, 'PUT', 'api/v1/titles/1/' . $mark), 403, 'demo_mode');
        }

        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/admin/users'), 403, 'forbidden');
    }

    /** Everybody is the same account there, so only the network that guessed is stopped. */
    public function testWrongCodesStopOnlyTheNetworkThatTypedThem(): void
    {
        $pairing = $this->startPairing();
        $this->actingAs($this->visitors);
        $this->typeWrongCodesFrom('10.3.0.1');

        $stopped = (string) $this->visit('pair?code=' . $pairing['user_code'])->response()->getBody();
        $this->assertStringNotContainsString('name="action"', $stopped);

        service('superglobals')->setServer('REMOTE_ADDR', '10.3.0.2');
        $this->submit('pair', ['code' => $pairing['user_code'], 'action' => 'approve']);

        $this->assertSame(lang('Identity.pair.approved'), $_SESSION['message'] ?? null);
        service('superglobals')->unsetServer('REMOTE_ADDR');
    }

    public function testWithDemoOffWrongCodesStopTheAccount(): void
    {
        $pairing = $this->startPairing();
        $this->demo(false);
        $this->actingAs($this->visitors);
        $this->typeWrongCodesFrom('10.3.0.1');

        service('superglobals')->setServer('REMOTE_ADDR', '10.3.0.2');
        $this->submit('pair', ['code' => $pairing['user_code'], 'action' => 'approve']);

        $this->assertArrayNotHasKey('message', $_SESSION);
        $this->assertStringContainsString('Too many attempts', (string) ($_SESSION['error'] ?? ''));
        service('superglobals')->unsetServer('REMOTE_ADDR');
    }

    public function testOneHostCannotFillTheWaitingPairings(): void
    {
        // Thirty /64 networks of one /48, one code each.
        for ($i = 0; $i < 30; $i++) {
            service('attemptThrottle')->hitPairingStart(sprintf('2001:db8:1:%x::1', $i));
        }

        // Another /48 is not concerned.
        service('attemptThrottle')->hitPairingStart('2001:db8:2::1');

        $this->expectException(IdentityException::class);
        service('attemptThrottle')->hitPairingStart('2001:db8:1:ff::1');
    }

    public function testWithDemoOffOnlyTheNetworkCountsForPairingStarts(): void
    {
        $this->demo(false);

        for ($i = 0; $i <= 30; $i++) {
            service('attemptThrottle')->hitPairingStart(sprintf('2001:db8:1:%x::1', $i));
        }

        $this->addToAssertionCount(1);
    }

    private function typeWrongCodesFrom(string $address): void
    {
        service('superglobals')->setServer('REMOTE_ADDR', $address);

        for ($i = 0; $i < 10; $i++) {
            $this->visit('pair?code=BCDF-GHJK');
        }
    }

    /** @return array{device_code: string, user_code: string} */
    private function startPairing(string $name = 'Living room', string $platform = 'google_tv'): array
    {
        $response = $this->anonymous('POST', 'api/v1/devices/pair', ['name' => $name, 'platform' => $platform]);
        $response->assertStatus(201);

        return $this->json($response);
    }

    /** @param array{device_code: string} $pairing */
    private function poll(array $pairing): TestResponse
    {
        return $this->anonymous('POST', 'api/v1/devices/pair/token', ['device_code' => $pairing['device_code']]);
    }

    /** @param array{device_code: string} $pairing an approved one */
    private function collect(array $pairing): string
    {
        $response = $this->poll($pairing);
        $response->assertStatus(200);

        return $this->json($response)['token'];
    }

    /** @return array{0: string, 1: int} the token and the device id */
    private function pairedTelevision(string $name, string $platform = 'google_tv'): array
    {
        $pairing = $this->startPairing($name, $platform);
        $this->actingAs($this->visitors);
        $this->submit('pair', ['code' => $pairing['user_code'], 'action' => 'approve']);
        $token = $this->collect($pairing);

        return [$token, (int) $this->db->table('devices')->selectMax('id')->get()->getRow()->id];
    }

    /** A library of the demo account with one scanned MP4; the file's id. */
    private function withAFilm(): int
    {
        $this->media = new TemporaryDirectory();
        mkdir($this->media->path . '/root/films', recursive: true);
        mkdir($this->media->path . '/cache');
        $this->media->file('root/films/a.mp4', 'a film');
        config(Pms::class)->mediaRoots = 'main:' . $this->media->path . '/root';
        config(Pms::class)->cachePath  = $this->media->path . '/cache';
        $this->freshServices();

        $library = service('libraryAccess')->create(Actor::of($this->visitors), 'Films', LibraryKind::Movies, null, 'main', 'films');

        $this->db->table('media_files')->insert([
            'library_folder_id' => service('libraries')->folders($library->id)[0]->id,
            'relative_path'     => 'a.mp4',
            'size_bytes'        => 6,
            'modified_at'       => '2026-12-01 10:00:00+00',
            'container'         => 'mov,mp4,m4a,3gp,3g2,mj2',
            'duration_ms'       => 600_000,
            'probed_at'         => '2026-12-01 10:00:00+00',
        ]);
        $file = (int) $this->db->insertID();

        $this->db->table('media_streams')->insert(['media_file_id' => $file, 'stream_index' => 0, 'kind' => 'video', 'codec' => 'h264', 'profile' => 'High', 'level' => 40, 'width' => 1280, 'height' => 720, 'bit_depth' => 8, 'is_default' => true]);
        $this->db->table('media_streams')->insert(['media_file_id' => $file, 'stream_index' => 1, 'kind' => 'audio', 'codec' => 'aac', 'channels' => 2, 'language' => 'en', 'is_default' => true]);

        return $file;
    }
}
