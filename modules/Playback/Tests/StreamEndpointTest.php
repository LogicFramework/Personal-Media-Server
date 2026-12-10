<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Playback\Config\Services;

/**
 * @internal
 */
final class StreamEndpointTest extends PlaybackTestCase
{
    use FeatureTestTrait;

    public function testValidGrantHandsDeliveryToNginx(): void
    {
        $grant = Services::grants()->issue('main', 'Show/b #1 100% é?.mkv');

        $result = $this->get("stream/{$grant->token}/file");

        $result->assertStatus(200);
        $result->assertHeader('X-Accel-Redirect', '/_media/main/Show/b%20%231%20100%25%20%C3%A9%3F.mkv');
        $result->assertHeader('Content-Type', 'video/x-matroska');
        $result->assertHeader('Cache-Control', 'private, no-store');
        $result->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function testExpiredGrantIsRefused(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');
        $this->advance('25 hours');

        $this->assertRefused($grant->token);
    }

    public function testRevokedGrantIsRefused(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');
        Services::grants()->revoke($grant->id);

        $this->assertRefused($grant->token);
    }

    public function testUnknownGrantIsRefused(): void
    {
        $this->assertRefused('pmsg_' . str_repeat('A', 43));
    }

    public function testRequestCannotAimAGrantAtAnotherFile(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');

        // The URL has no file parameter, and extra input changes nothing.
        $this->get("stream/{$grant->token}/file", ['path' => '../secret.txt'])
            ->assertHeader('X-Accel-Redirect', '/_media/main/a.mp4');

        $this->expectException(PageNotFoundException::class);
        $this->get("stream/{$grant->token}/file/Show");
    }

    public function testPreflightAllowsRangeRequests(): void
    {
        $result = $this->options('stream/anything/file');

        $result->assertStatus(204);
        $result->assertHeader('Access-Control-Allow-Headers', 'Content-Type, Accept-Encoding, Range');
    }

    private function assertRefused(string $token): void
    {
        $result = $this->get("stream/{$token}/file");

        $result->assertStatus(404);
        $result->assertHeaderMissing('X-Accel-Redirect');
    }
}
