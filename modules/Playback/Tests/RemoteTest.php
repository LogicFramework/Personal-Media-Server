<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Playback\Services\Remote\RemotePlayers;

/**
 * The phone as a remote: an open player of an account reports where it is and takes what a phone
 * of the same account asked. Another account sees and controls nothing of it.
 *
 * @internal
 */
final class RemoteTest extends ActivityTestCase
{
    private const STATE = [
        'title' => 'Small Film', 'playing' => true, 'position_ms' => 60_000, 'duration_ms' => 600_000,
        'audio' => [['index' => 1, 'label' => 'English', 'selected' => true], ['index' => 2, 'label' => 'Română', 'selected' => false]],
        'subtitles' => [['id' => 7, 'label' => 'English', 'selected' => false]],
        'marker' => 'intro', 'has_next' => false,
    ];

    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?array $body = null, int $status = 200): array
    {
        $response = $this->api($method, $path, $body);
        $response->assertStatus($status);

        return json_decode((string) $response->response()->getBody(), true) ?? [];
    }

    public function testAPhoneControlsThePlayerOfTheSameAccount(): void
    {
        $movie = $this->movie('Small Film');
        $this->watchAs($this->ana);

        // The television's player registers and reports.
        $id = $this->request('POST', 'api/v1/remote/players', ['media_file_id' => $movie['file'], 'state' => self::STATE], 201)['id'];
        $this->assertTrue(RemotePlayers::isId($id));
        $this->assertSame(['commands' => []], $this->request('PUT', "api/v1/remote/players/{$id}", ['state' => self::STATE]));

        // The phone sees it, with what the player said.
        $players = $this->request('GET', 'api/v1/remote/players')['data'];
        $this->assertCount(1, $players);
        $this->assertSame([$id, $movie['file'], 'Small Film', true, 60_000, 'intro'], [
            $players[0]['id'], $players[0]['media_file_id'], $players[0]['title'], $players[0]['playing'], $players[0]['position_ms'], $players[0]['marker'],
        ]);
        $this->assertSame(['Română'], array_column(array_filter($players[0]['audio'], static fn (array $t): bool => ! $t['selected']), 'label'));

        // The phone presses; the player gets each command once, in order.
        $this->request('POST', "api/v1/remote/players/{$id}/commands", ['command' => 'pause'], 202);
        $this->request('POST', "api/v1/remote/players/{$id}/commands", ['command' => 'skip', 'value' => 30], 202);
        $this->request('POST', "api/v1/remote/players/{$id}/commands", ['command' => 'subtitle', 'value' => 7], 202);
        $this->assertSame(
            ['commands' => [['command' => 'pause', 'value' => null], ['command' => 'skip', 'value' => 30], ['command' => 'subtitle', 'value' => 7]]],
            $this->request('PUT', "api/v1/remote/players/{$id}", ['state' => self::STATE]),
        );
        $this->assertSame(['commands' => []], $this->request('PUT', "api/v1/remote/players/{$id}", ['state' => self::STATE]));

        // Leaving the page takes it off the list.
        $this->request('DELETE', "api/v1/remote/players/{$id}", status: 204);
        $this->assertSame([], $this->request('GET', 'api/v1/remote/players')['data']);
    }

    public function testAnotherAccountSeesAndControlsNothing(): void
    {
        $movie = $this->movie('Small Film');
        $this->watchAs($this->ana);
        $id = $this->request('POST', 'api/v1/remote/players', ['media_file_id' => $movie['file'], 'state' => self::STATE], 201)['id'];

        $this->watchAs($this->admin);
        $this->assertSame([], $this->request('GET', 'api/v1/remote/players')['data']);
        $this->request('POST', "api/v1/remote/players/{$id}/commands", ['command' => 'pause'], 404);
        $this->request('PUT', "api/v1/remote/players/{$id}", ['state' => self::STATE], 404);
        $this->request('DELETE', "api/v1/remote/players/{$id}", status: 404);

        // Nor does an account register a player of a file it may not play.
        $this->watchAs($this->bob);
        $this->request('POST', 'api/v1/remote/players', ['media_file_id' => $movie['file'], 'state' => self::STATE], 404);

        $this->watchAs($this->ana);
        $this->assertSame(['commands' => []], $this->request('PUT', "api/v1/remote/players/{$id}", ['state' => self::STATE]));
    }

    public function testAPlayerThatStoppedAnsweringDisappears(): void
    {
        $movie = $this->movie('Small Film');
        $this->watchAs($this->ana);
        $id = $this->request('POST', 'api/v1/remote/players', ['media_file_id' => $movie['file'], 'state' => self::STATE], 201)['id'];
        $this->assertSame(0, $this->request('GET', 'api/v1/remote/players')['data'][0]['seen_ms_ago'] > 1000 ? 1 : 0);

        $this->db->table('remote_players')->where('id', $id)->update(['seen_at_ms' => (int) floor(microtime(true) * 1000) - RemotePlayers::AWAY_MS - 1]);

        $this->assertSame([], $this->request('GET', 'api/v1/remote/players')['data']);
        $this->request('POST', "api/v1/remote/players/{$id}/commands", ['command' => 'play'], 404);
        // It answers again: it is back, as itself.
        $this->request('PUT', "api/v1/remote/players/{$id}", ['state' => self::STATE]);
        $this->assertSame([$id], array_column($this->request('GET', 'api/v1/remote/players')['data'], 'id'));
    }

    public function testWhatIsSentIsCheckedAndKeptSmall(): void
    {
        $movie = $this->movie('Small Film');
        $this->watchAs($this->ana);
        $this->request('POST', 'api/v1/remote/players', ['media_file_id' => $movie['file'], 'state' => ['playing' => 'yes', 'position_ms' => 0]], 422);
        $id = $this->request('POST', 'api/v1/remote/players', ['media_file_id' => $movie['file'], 'state' => [
            'playing' => false, 'position_ms' => 0, 'title' => str_repeat('é', 300), 'secret' => 'dropped',
            'audio' => [['index' => -1, 'label' => 'bad'], ['index' => 3, 'label' => 'ok', 'selected' => true]],
        ]], 201)['id'];

        $player = $this->request('GET', 'api/v1/remote/players')['data'][0];
        $this->assertSame(200, mb_strlen($player['title']));
        $this->assertArrayNotHasKey('secret', $player);
        $this->assertSame([['index' => 3, 'label' => 'ok', 'selected' => true]], $player['audio']);

        foreach ([['command' => 'format'], ['command' => 'seek'], ['command' => 'seek', 'value' => -1], ['command' => 'skip', 'value' => 0], ['command' => 'skip', 'value' => 99_999], ['command' => 'audio', 'value' => '2']] as $body) {
            $this->request('POST', "api/v1/remote/players/{$id}/commands", $body, 422);
        }

        // A phone pressing on and on fills no table: the newest twenty wait.
        for ($i = 1; $i <= 25; $i++) {
            $this->request('POST', "api/v1/remote/players/{$id}/commands", ['command' => 'seek', 'value' => $i * 1000], 202);
        }

        $commands = $this->request('PUT', "api/v1/remote/players/{$id}", ['state' => ['playing' => false, 'position_ms' => 0]])['commands'];
        $this->assertCount(20, $commands);
        $this->assertSame(6000, $commands[0]['value']);
        $this->assertSame(25_000, $commands[19]['value']);
    }

    public function testThePhonePageIsThereAndInTheMenu(): void
    {
        $this->watchAs($this->ana);
        $page = (string) $this->visit('remote')->response()->getBody();

        $this->assertStringContainsString('data-phone-remote', $page);
        $this->assertStringContainsString(esc(lang('Playback.remote.none')), $page);
        $this->assertStringContainsString('href="/remote"', $page);
    }
}
