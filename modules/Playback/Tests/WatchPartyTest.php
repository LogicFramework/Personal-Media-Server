<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * Watching one file together: a party holds the place and whether it plays; each member needs
 * access to the file, as for any playback.
 *
 * @internal
 */
final class WatchPartyTest extends ActivityTestCase
{
    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?array $body = null, int $status = 200): array
    {
        $response = $this->api($method, $path, $body);
        $response->assertStatus($status);

        return json_decode((string) $response->response()->getBody(), true) ?? [];
    }

    private function assertNotFound(string $path): void
    {
        try {
            $status = $this->visit($path)->response()->getStatusCode();
        } catch (PageNotFoundException) {
            $status = 404;
        }

        $this->assertSame(404, $status, $path);
    }

    public function testMembersShareWhereTheFilmIsAndWhetherItPlays(): void
    {
        $movie = $this->movie('Small Film');

        $this->watchAs($this->ana);
        $created = $this->request('POST', 'api/v1/parties', ['media_file_id' => $movie['file'], 'position_ms' => 42_000], 201);
        $code    = $created['code'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $code);
        $this->assertSame('/party/' . $code, $created['url']);

        $state = $this->request('GET', 'api/v1/parties/' . $code);
        $this->assertFalse($state['playing']);
        $this->assertSame(42_000, $state['position_ms']);
        $this->assertSame([['name' => 'Main', 'you' => true]], array_map(static fn (array $m): array => ['name' => $m['name'], 'you' => $m['you']], $state['members']));

        // The link opens the player in the party.
        $this->watchAs($this->admin);
        $location = (string) $this->visit('party/' . $code)->response()->getHeaderLine('Location');
        $this->assertSame('/play/' . $movie['file'] . '?party=' . $code, parse_url($location, PHP_URL_PATH) . '?' . parse_url($location, PHP_URL_QUERY));
        $this->assertStringContainsString('data-party="' . $code . '"', (string) $this->visit('play/' . $movie['file'] . '?party=' . $code)->response()->getBody());

        $changed = $this->request('PUT', 'api/v1/parties/' . $code, ['playing' => true, 'position_ms' => 50_000]);
        $this->assertTrue($changed['playing']);
        $this->assertSame(1, $changed['revision']);

        $this->watchAs($this->ana);
        $state = $this->request('GET', 'api/v1/parties/' . $code);
        $this->assertTrue($state['playing']);
        $this->assertCount(2, $state['members']);

        $this->request('PUT', 'api/v1/parties/' . $code, ['playing' => 'yes', 'position_ms' => 1], 422);
    }

    public function testSomeoneWithoutAccessToTheFileCannotJoinOrRead(): void
    {
        $movie = $this->movie('Small Film');
        $this->watchAs($this->ana);
        $code = $this->request('POST', 'api/v1/parties', ['media_file_id' => $movie['file']], 201)['code'];

        // Bob may not watch Ana's films: the link and the party are unknown to him.
        $this->watchAs($this->bob);
        $this->assertNotFound('party/' . $code);
        $this->request('GET', 'api/v1/parties/' . $code, null, 404);
        $this->assertNotFound('play/' . $movie['file'] . '?party=' . $code);

        // Nor can a party be started for a file one may not play.
        $this->request('POST', 'api/v1/parties', ['media_file_id' => $movie['file']], 404);
    }

    public function testThePartyEndsWithItsLastMember(): void
    {
        $movie = $this->movie('Small Film');
        $this->watchAs($this->ana);
        $code = $this->request('POST', 'api/v1/parties', ['media_file_id' => $movie['file']], 201)['code'];

        $this->request('DELETE', 'api/v1/parties/' . $code, null, 204);
        $this->assertSame(0, $this->db->table('watch_parties')->countAllResults());
        $this->request('GET', 'api/v1/parties/' . $code, null, 404);
    }
}
