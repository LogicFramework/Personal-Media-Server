<?php

declare(strict_types=1);

namespace Modules\Activity\Tests;

use CodeIgniter\Events\Events;
use Config\Services;
use Modules\Activity\Services\Notifications;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Catalog\Events\TitlesLinked;

/**
 * The header bell: who hears of a new title (only those who may see it, decided when the list is
 * read), updates for administrators only, and read state kept per account.
 *
 * @internal
 */
final class NotificationsTest extends ActivityTestCase
{
    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('notifications');
    }

    public function testAMemberHearsOnlyOfTitlesTheyMaySeeNow(): void
    {
        $movie = $this->movie('Amber');
        $this->announce();

        $this->watchAs($this->ana);
        $this->assertSame([['movie', $movie['id']]], $this->entries());
        $this->assertSame(1, $this->unread());

        // Bob has no grant: nothing, not even a count.
        $this->watchAs($this->bob);
        $this->assertSame([], $this->entries());
        $this->assertSame(0, $this->unread());

        // A grant given later shows what is already there; taken back, it hides it again.
        service('accessGrants')->add((int) $this->bob->id, [['scope' => 'movie', 'scope_id' => $movie['id']]], null, null, 'test');
        $this->watchAs($this->bob);
        $this->assertSame([['movie', $movie['id']]], $this->entries());

        $this->restrictTo($this->bob);
        $this->watchAs($this->bob);
        $this->assertSame([], $this->entries());
        $this->assertSame(1, $this->db->table('notifications')->countAllResults());
    }

    public function testTheEpisodesOfAShowAddedOnADayAreOneEntry(): void
    {
        $show = $this->show('Lighthouse', ['1x2', '1x1']);
        $this->announce();
        $this->watchAs($this->ana);

        $data = $this->read('notifications');

        $this->assertCount(1, $data['data']);
        $entry = $data['data'][0];
        $this->assertSame('episodes', $entry['kind']);
        $this->assertSame($show['id'], $entry['title']['id']);
        $this->assertSame([$show['episodes']['1x1'], $show['episodes']['1x2']], array_column($entry['episodes'], 'id'));
        $this->assertCount(2, $entry['ids']);
        $this->assertFalse($entry['read']);
        $this->assertSame(2, $data['meta']['unread']);
    }

    public function testReadStateIsKeptPerAccount(): void
    {
        $amber = $this->movie('Amber');
        $this->announce();

        $this->watchAs($this->ana);
        $ids = $this->read('notifications')['data'][0]['ids'];
        $this->api('POST', 'api/v1/notifications/read', ['ids' => $ids])->assertStatus(204);
        $this->assertSame(0, $this->unread());
        $this->assertTrue($this->read('notifications')['data'][0]['read']);

        // The administrator sees every library and has read nothing.
        $this->watchAs($this->admin);
        $this->assertSame(1, $this->unread());
        $this->api('POST', 'api/v1/notifications/read', ['all' => true])->assertStatus(204);
        $this->assertSame(0, $this->unread());

        // What arrives after "all" is unread again, for both.
        $basil = $this->movie('Basil');
        $this->announce();
        $this->assertSame(1, $this->unread());
        $this->watchAs($this->ana);
        $this->assertSame([['movie', $basil['id']], ['movie', $amber['id']]], $this->entries());
        $this->assertSame(1, $this->unread());
    }

    public function testMarkingWhatOneDoesNotHearOfShowsNothing(): void
    {
        $this->movie('Amber');
        $this->announce();
        $id = (int) $this->db->table('notifications')->get()->getRowArray()['id'];

        $this->watchAs($this->bob);
        $this->api('POST', 'api/v1/notifications/read', ['ids' => [$id, 999999]])->assertStatus(204);
        $this->assertSame([], $this->entries());

        // Ana's state is her own.
        $this->watchAs($this->ana);
        $this->assertSame(1, $this->unread());
    }

    public function testUpdatesAreForAdministratorsOnlyAndOncePerVersion(): void
    {
        service('notifications')->recordUpdate('v0.4.0');
        service('notifications')->recordUpdate('v0.4.0');

        $this->watchAs($this->admin);
        $entries = $this->read('notifications')['data'];
        $this->assertCount(1, $entries);
        $this->assertSame(['update', 'v0.4.0', null], [$entries[0]['kind'], $entries[0]['version'], $entries[0]['title']]);

        $this->watchAs($this->ana);
        $this->assertSame([], $this->entries());
        $this->assertSame(0, $this->unread());
    }

    public function testLinkingAnnouncesNewTitlesOnceAndOnlyRecentOnes(): void
    {
        $old   = $this->movie('Amber');
        $fresh = $this->movie('Basil');
        // Amber came long before the window: no one is told now.
        $this->db->table('titles')->where('id', $old['id'])->update(['added_at' => '2025-01-01 00:00:00']);

        Events::trigger(TitlesLinked::EVENT, new TitlesLinked($this->films->id));
        Events::trigger(TitlesLinked::EVENT, new TitlesLinked($this->films->id));

        $this->assertSame([$fresh['id']], array_map(intval(...), array_column($this->db->table('notifications')->get()->getResultArray(), 'title_id')));
    }

    public function testWhatIsNewIsReadForTheWholeServerAfterAMarkAndAnnouncedOnce(): void
    {
        $heard = 0;
        $count = static function () use (&$heard): void {
            $heard++;
        };
        Events::on(Notifications::RECORDED, $count);

        try {
            $start = service('notifications')->latestId();
            $movie = $this->movie('Amber');
            $show  = $this->show('Lighthouse', ['1x2', '1x1']);
            $this->announce();
            $this->announce();
            service('notifications')->recordUpdate('v2.0.0');
            service('notifications')->recordUpdate('v2.0.0');
        } finally {
            Events::removeListener(Notifications::RECORDED, $count);
        }

        // Repeats store nothing, so they announce nothing.
        $this->assertSame(2, $heard);

        // since() reads for the whole server, as an administrator sees it.
        $read = service('notifications')->since($start);
        $this->assertSame(service('notifications')->latestId(), $read['through']);
        $this->assertSame(['movie', 'episodes', 'update'], array_column($read['entries'], 'kind'));
        $this->assertSame($movie['id'], $read['entries'][0]['title']['id']);
        $this->assertSame([1, 2], array_column($read['entries'][1]['episodes'], 'episode_number'));
        $this->assertSame($show['id'], $read['entries'][1]['title']['id']);
        $this->assertSame('v2.0.0', $read['entries'][2]['version']);

        $this->assertSame(['through' => $read['through'], 'entries' => []], service('notifications')->since($read['through']));
    }

    public function testTheApiNeedsASignInACsrfTokenAndAValidBody(): void
    {
        $this->api('GET', 'api/v1/notifications')->assertStatus(401);

        $this->watchAs($this->ana);

        foreach ([[], ['ids' => []], ['ids' => ['3']], ['ids' => [0]], ['all' => 'yes'], ['ids' => range(1, 501)]] as $body) {
            $this->assertProblem($this->api('POST', 'api/v1/notifications/read', $body), 422, 'validation_failed');
        }

        $this->headers = ['Content-Type' => 'application/json'];
        $this->requestBody = '{"all": true}';
        $this->send('POST', 'api/v1/notifications/read')->assertStatus(403);
        $this->assertSame(0, $this->db->table('notification_marks')->countAllResults());
    }

    public function testThePageAndTheBellWorkWithoutJavaScript(): void
    {
        $movie = $this->movie('Amber');
        $this->announce();
        $this->watchAs($this->ana);

        $page = $this->visit('notifications');
        $page->assertStatus(200);
        $html = (string) $page->response()->getBody();
        $this->assertStringContainsString('href="/titles/' . $movie['id'] . '"', $html);
        // The bell in the header carries the count.
        $this->assertStringContainsString('data-notification-count>1</span>', $html);

        $this->visit('notifications/panel')->assertSee('Amber');

        $this->submit('notifications/read', ['all' => '1'])->assertRedirectTo('/notifications');
        $this->assertSame(0, $this->unread());
        $this->assertStringContainsString('data-notification-count hidden>', (string) $this->visit('notifications')->response()->getBody());
    }

    private function announce(): void
    {
        service('notifications')->recordAdded($this->films->id);
    }

    /** @return list<array{string, int}> kind and movie or show id of each entry */
    private function entries(): array
    {
        return array_map(static fn (array $e): array => [$e['kind'], $e['title']['id'] ?? 0], $this->read('notifications')['data']);
    }

    private function unread(): int
    {
        return $this->read('notifications')['meta']['unread'];
    }
}
