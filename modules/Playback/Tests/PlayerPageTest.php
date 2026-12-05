<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Modules\Playback\Services\Decision\PlaybackMode;
use Modules\Playback\Services\Decision\ReasonCode;
use Modules\Playback\Tests\Support\SessionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The web player page and the way to it from a library (docs/UI-UX.md, Player).
 *
 * @internal
 */
final class PlayerPageTest extends SessionTestCase
{
    public function testThePageNeedsASignedInAccount(): void
    {
        $this->visit('play/' . $this->mediaFile('a.mp4'))->assertRedirectTo(site_url('login'));
    }

    public function testThePageNamesTheFileAndHoldsNoGrant(): void
    {
        $file = $this->mediaFile('Movie <1>.mp4');
        $this->watchAs($this->ana);

        $response = $this->visit('play/' . $file);
        $response->assertStatus(200);
        $body = (string) $response->response()->getBody();

        $this->assertStringContainsString('data-file="' . $file . '"', $body);
        $this->assertStringContainsString('data-start-ms="0"', $body);
        $this->assertStringContainsString('href="/libraries/' . $this->films->id . '"', $body);
        $this->assertStringContainsString('Movie &lt;1&gt;.mp4', $body);
        $this->assertStringNotContainsString('ana/films', $body);
        $this->assertStringNotContainsString('/stream/', $body);
        // Opening the page starts nothing; the player's script does.
        $this->assertSame(0, $this->db->table('playback_sessions')->countAllResults());
    }

    /** @return iterable<string, array{string}> */
    public static function hidden(): iterable
    {
        yield 'another account' => ['other'];

        yield 'a disabled library' => ['disabled'];

        yield 'no such file' => ['unknown'];

        yield 'a number too long for any id' => ['long'];
    }

    #[DataProvider('hidden')]
    public function testWhatMayNotBePlayedHasNoPage(string $case): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($case === 'other' ? $this->bob : $this->ana);

        if ($case === 'disabled') {
            service('libraries')->update($this->films->id, $this->films->name, null, false);
        }

        $id = match ($case) {
            'unknown' => (string) ($file + 1000),
            'long'    => str_repeat('9', 30),
            default   => (string) $file,
        };

        $this->expectException(PageNotFoundException::class);
        $this->visit('play/' . $id);
    }

    public function testTheLibraryPageLeadsToThePlayer(): void
    {
        $read    = $this->mediaFile('a.mp4');
        $unread  = $this->mediaFile('b.mp4');
        $missing = $this->mediaFile('c.mp4', write: false);
        $this->db->table('media_files')->where('id', $unread)->update(['container' => null]);
        $this->db->table('media_files')->where('id', $missing)->update(['status' => 'missing', 'missing_since' => '2026-12-02 10:00:00+00']);
        $this->watchAs($this->ana);

        $page = (string) $this->visit('libraries/' . $this->films->id)->response()->getBody();

        $this->assertStringContainsString('href="/play/' . $read . '"', $page);
        $this->assertStringNotContainsString('href="/play/' . $unread . '"', $page);
        $this->assertStringNotContainsString('href="/play/' . $missing . '"', $page);
    }

    /** The script looks every code up in these tables. */
    public function testTheStringsCoverEveryModeAndReason(): void
    {
        foreach (['en', 'ro'] as $locale) {
            $strings = require dirname(__DIR__) . "/Language/{$locale}/Playback.php";

            foreach (PlaybackMode::cases() as $mode) {
                if (in_array($mode, [PlaybackMode::Direct, PlaybackMode::Remux, PlaybackMode::AudioTranscode], true)) {
                    $this->assertArrayHasKey($mode->value, $strings['player']['modes'], $locale);
                }
            }

            foreach (ReasonCode::cases() as $reason) {
                // Codes that only ever refuse a request are translated under "error".
                $this->assertTrue(
                    isset($strings['player']['reasons'][$reason->value]) || isset($strings['error'][$reason->value]),
                    "{$locale}: {$reason->value}",
                );
            }
        }
    }
}
