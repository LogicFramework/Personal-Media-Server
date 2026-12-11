<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\ApiTestCase;

/**
 * Taking a movie or show off "Continue watching": for one profile, without
 * losing what was watched, until it is played again.
 *
 * @internal
 */
final class ContinueRemovalTest extends ApiTestCase
{
    public function testARemovedTitleReturnsWhenPlayedAgain(): void
    {
        $amber = $this->movie('Amber');
        $show  = $this->show('Going', ['1x1', '1x2']);
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 200_000);
        $this->watch($show['files']['1x1'], 590_000);
        $this->assertSame([[$show['id'], 'next'], [$amber['id'], 'resume']], $this->entries());
        $progress = $this->progressRows();
        $history  = $this->db->table('watch_history')->orderBy('id')->get()->getResultArray();
        $this->assertStringContainsString('/titles/' . $show['id'] . '/continue/remove', $this->page('/'));

        $this->submit("titles/{$show['id']}/continue/remove")->assertRedirect();
        $this->assertSame([[$amber['id'], 'resume']], $this->entries());
        $this->submit("titles/{$amber['id']}/continue/remove")->assertRedirect();
        $this->assertSame([], $this->entries());
        $this->assertStringNotContainsString('/continue/remove', $this->page('/'));

        // Nothing watched is lost.
        $kept = static fn (array $rows): array => array_map(static fn (array $row): array => array_diff_key($row, ['continue_hidden' => 0]), $rows);
        $this->assertSame($kept($progress), $kept($this->progressRows()));
        $this->assertSame($history, $this->db->table('watch_history')->orderBy('id')->get()->getResultArray());
        $this->assertCount(2, $this->read('history')['data']);

        $this->watch($show['files']['1x2'], 200_000);
        $this->assertSame([[$show['id'], 'resume']], $this->entries());
        $this->watch($amber['file'], 300_000);
        $this->assertSame([[$amber['id'], 'resume'], [$show['id'], 'resume']], $this->entries());
    }

    public function testRemovalIsOfOneProfileAndOfWhatTheAccountSees(): void
    {
        $amber  = $this->movie('Amber');
        $secret = $this->movie('Dune', $this->bobs);
        $second = $this->createProfile($this->ana, 'Second')->id;
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 200_000);
        $this->select($this->ana, $second);
        $this->watch($amber['file'], 300_000);
        $this->submit("titles/{$amber['id']}/continue/remove")->assertRedirect();
        $this->assertSame([], $this->entries());
        $this->select($this->ana, $this->profiles[(int) $this->ana->id]->id);
        $this->assertSame([[$amber['id'], 'resume']], $this->entries());

        $this->assertSubmitNotFound("titles/{$secret['id']}/continue/remove", []);
        $this->assertSubmitNotFound('titles/999999/continue/remove', []);
        $this->assertSame(1, $this->db->table('playback_progress')->where('continue_hidden', 1)->countAllResults());
    }

    public function testTheApiRemovesATitle(): void
    {
        $amber = $this->movie('Amber');
        $show  = $this->show('Going', ['1x1', '1x2']);
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 200_000);
        $this->watch($show['files']['1x1'], 590_000);
        $token = $this->device($this->ana);

        // By an episode, the whole show is taken off.
        $this->bearer($token, 'DELETE', "api/v1/titles/{$show['episodes']['1x2']}/continue")->assertStatus(204);
        $this->bearer($token, 'DELETE', "api/v1/titles/{$amber['id']}/continue")->assertStatus(204);

        $this->assertSame([], $this->json($this->bearer($token, 'GET', 'api/v1/continue-watching'))['data']);
        $this->assertCount(2, $this->progressRows());
    }

    public function testTheApiRefusesAHiddenTitle(): void
    {
        $secret = $this->movie('Dune', $this->bobs);
        $token  = $this->device($this->ana);

        foreach ([$secret['id'], 999999, str_repeat('9', 30)] as $id) {
            $this->assertProblem($this->bearer($token, 'DELETE', "api/v1/titles/{$id}/continue"), 404, 'not_found');
        }
    }

    public function testACookieRequestStillNeedsCsrf(): void
    {
        $amber = $this->movie('Amber');
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 200_000);

        $this->assertProblem($this->send('DELETE', "api/v1/titles/{$amber['id']}/continue"), 403, 'csrf_invalid');
        $this->assertSame([[$amber['id'], 'resume']], $this->entries());

        $this->api('DELETE', "api/v1/titles/{$amber['id']}/continue")->assertStatus(204);
        $this->assertSame([], $this->entries());
    }

    /** @return list<array{int, string}> movie or show id and kind of the continue list */
    private function entries(): array
    {
        return array_map(
            static fn (array $e): array => [$e['title']['show']['id'] ?? $e['title']['id'], $e['kind']],
            $this->read('continue-watching')['data'],
        );
    }
}
