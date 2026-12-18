<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\ApiTestCase;

/**
 * Lists a person names themselves: in an order of their own, shared read-only with other accounts,
 * which see only the titles their own libraries hold.
 *
 * @internal
 */
final class CustomListsTest extends ApiTestCase
{
    public function testAPersonKeepsAListInTheirOwnOrder(): void
    {
        $amber = $this->movie('Amber');
        $birch = $this->movie('Birch');
        $cedar = $this->show('Cedar', ['1x1']);
        $this->watchAs($this->ana);

        $this->submit('lists', ['name' => '  For the weekend  '])->assertRedirect();
        $list = (int) $this->db->table('custom_lists')->get()->getRow()->id;
        $this->assertSame('For the weekend', $this->db->table('custom_lists')->get()->getRow()->name);

        foreach ([$birch['id'], $amber['id'], $cedar['id']] as $title) {
            $this->submit("lists/{$list}/items", ['title_id' => (string) $title])->assertRedirect();
        }

        // Twice is once, and an episode is not a list entry.
        $this->submit("lists/{$list}/items", ['title_id' => (string) $amber['id']]);
        $this->submit("lists/{$list}/items", ['title_id' => (string) $cedar['episodes']['1x1']]);
        $this->assertSame([$birch['id'], $amber['id'], $cedar['id']], $this->order($list));

        $this->submit("lists/{$list}/items/{$amber['id']}/move", ['step' => '-1']);
        $this->assertSame([$amber['id'], $birch['id'], $cedar['id']], $this->order($list));
        $this->submit("lists/{$list}/items/{$cedar['id']}/move", ['step' => '1']); // already last
        $this->submit("lists/{$list}/items/{$birch['id']}/delete");
        $this->assertSame([$amber['id'], $cedar['id']], $this->order($list));

        $page = $this->page("lists/{$list}");
        $this->assertLessThan(strpos($page, 'Cedar'), strpos($page, 'Amber'));
        $this->assertStringContainsString(esc(lang('Browse.lists.deleteConfirm')), $page);
        $this->assertStringContainsString('For the weekend', $this->page('lists'));

        // The title page offers its lists, and a new one made there holds it at once.
        $title = $this->page("titles/{$birch['id']}");
        $this->assertStringContainsString('name="list_id"', $title);
        $this->submit('lists/items', ['list_id' => (string) $list, 'title_id' => (string) $birch['id'], 'from' => "/titles/{$birch['id']}"])
            ->assertRedirectTo(site_url("titles/{$birch['id']}"));
        $this->submit('lists', ['name' => 'Classics', 'title_id' => (string) $birch['id'], 'from' => "/titles/{$birch['id']}"]);
        $classics = (int) $this->db->table('custom_lists')->where('name', 'Classics')->get()->getRow()->id;
        $this->assertSame([$birch['id']], $this->order($classics));

        $this->submit('lists', ['name' => str_repeat('x', 101)]);
        $this->assertSame(2, $this->db->table('custom_lists')->countAllResults());
    }

    public function testASharedListShowsOnlyWhatTheReaderMaySee(): void
    {
        $amber = $this->movie('Amber');
        $dune  = $this->movie('Dune', $this->bobs);
        // Bob's library is Bob's; the administrator sees both.
        $this->watchAs($this->admin);
        $list = $this->json($this->api('POST', 'api/v1/lists', ['name' => 'Mixed']))['id'];
        $this->api('PUT', "api/v1/lists/{$list}/items/{$amber['id']}")->assertStatus(204);
        $this->api('PUT', "api/v1/lists/{$list}/items/{$dune['id']}")->assertStatus(204);
        $this->api('PATCH', "api/v1/lists/{$list}", ['shared_with' => [(int) $this->ana->id]])->assertStatus(200);

        // Ana reads it, without Bob's film, and without being able to change it.
        $this->watchAs($this->ana);
        $lists = $this->json($this->api('GET', 'api/v1/lists'));
        $this->assertSame([], $lists['own']);
        $this->assertSame([['id' => $list, 'name' => 'Mixed', 'owner' => 'Main', 'count' => 1]], $lists['shared']);
        $details = $this->json($this->api('GET', "api/v1/lists/{$list}"));
        $this->assertSame(['Amber'], array_column($details['items'], 'name'));
        $this->assertSame([false, []], [$details['mine'], $details['shared_with']]);
        $this->assertDocumented($details, 'CustomListDetails');
        $this->assertStringNotContainsString('Dune', $this->page("lists/{$list}"));

        $this->api('PUT', "api/v1/lists/{$list}/items/{$amber['id']}")->assertStatus(404);
        $this->api('PATCH', "api/v1/lists/{$list}", ['name' => 'Mine now'])->assertStatus(404);
        $this->api('DELETE', "api/v1/lists/{$list}")->assertStatus(404);
        $this->assertSubmitNotFound("lists/{$list}/delete", []);

        // Bob, not shared with, finds nothing.
        $this->watchAs($this->bob);
        $this->api('GET', "api/v1/lists/{$list}")->assertStatus(404);
        $this->assertNotFound("lists/{$list}");

        // Sharing with oneself or with nobody known is refused.
        $this->watchAs($this->admin);
        $this->api('PATCH', "api/v1/lists/{$list}", ['shared_with' => [(int) $this->admin->id]])->assertStatus(422);
        $this->api('PATCH', "api/v1/lists/{$list}", ['shared_with' => [999_999]])->assertStatus(422);
        $this->api('PUT', "api/v1/lists/{$list}/order", ['title_ids' => [$dune['id'], $amber['id'], 12345]])->assertStatus(204);
        $this->assertSame([$dune['id'], $amber['id']], $this->order($list));
    }

    public function testDeletingAnythingLeavesNoOrphans(): void
    {
        $amber = $this->movie('Amber');
        $birch = $this->movie('Birch');
        $this->watchAs($this->ana);
        $list = $this->json($this->api('POST', 'api/v1/lists', ['name' => 'Soon']))['id'];
        $this->api('PUT', "api/v1/lists/{$list}/items/{$amber['id']}");
        $this->api('PUT', "api/v1/lists/{$list}/items/{$birch['id']}");
        $carol = $this->createAccount('carol');
        $this->api('PATCH', "api/v1/lists/{$list}", ['shared_with' => [(int) $carol->id]])->assertStatus(200);

        // A title goes from the catalog: its place on the list goes with it.
        $this->db->table('titles')->where('id', $amber['id'])->delete();
        $this->assertSame([$birch['id']], $this->order($list));

        // An account it was shared with goes.
        service('accountAdministration')->delete((int) $this->admin->id, (int) $carol->id, null);
        $this->assertSame(0, $this->db->table('custom_list_shares')->countAllResults());

        // The list goes; the films stay.
        $this->submit("lists/{$list}/delete")->assertRedirectTo(site_url('lists'));
        $this->assertSame(0, $this->db->table('custom_list_items')->countAllResults());
        $this->seeInDatabase('titles', ['id' => $birch['id']]);

        // The person goes: their lists with them.
        $dave    = $this->createAccount('dave');
        $profile = $this->createProfile($dave, 'Main');
        $other   = service('profileLists')->createList($profile->id, 'Later');
        $this->db->table('custom_list_items')->insert(['list_id' => $other, 'title_id' => $birch['id'], 'position' => 1, 'added_at' => '2026-12-01 00:00:00']);
        service('accountAdministration')->delete((int) $this->admin->id, (int) $dave->id, null);
        $this->assertSame(0, $this->db->table('custom_lists')->countAllResults());
        $this->assertSame(0, $this->db->table('custom_list_items')->countAllResults());
    }

    public function testAMergedTitleKeepsItsPlace(): void
    {
        $amber = $this->movie('Amber');
        $copy  = $this->movie('Amber Copy');
        $this->watchAs($this->ana);
        $list = $this->json($this->api('POST', 'api/v1/lists', ['name' => 'One']))['id'];
        $this->api('PUT', "api/v1/lists/{$list}/items/{$copy['id']}");

        (new \Modules\Activity\Repositories\ListRepository($this->db))->follow($copy['id'], [$amber['id']]);

        $this->assertSame([$amber['id']], $this->order($list));
    }

    /** @return list<int> */
    private function order(int $listId): array
    {
        return array_map('intval', array_column(
            $this->db->table('custom_list_items')->where('list_id', $listId)->orderBy('position')->get()->getResultArray(),
            'title_id',
        ));
    }
}
