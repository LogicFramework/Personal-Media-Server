<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * The episodes of a show as a list or a grid, newest or oldest first: chosen on a show
 * page, kept for the person and used on every show.
 *
 * @internal
 */
final class EpisodeLayoutTest extends BrowseTestCase
{
    public function testTheChoiceIsKeptAndUsedOnEveryShow(): void
    {
        $first  = $this->show('Harbour', ['1x1', '1x2', '1x3']);
        $second = $this->show('Lantern', ['1x1', '1x2']);
        $this->watchAs($this->ana);

        // By default: a list, newest first.
        $page = $this->page("titles/{$first['id']}");
        $this->assertStringContainsString('pms-episodes-list', $page);
        $this->assertSame([3, 2, 1], $this->order($page, $first));

        $this->submit("titles/{$first['id']}/episodes/layout", ['order' => 'asc', 'season' => '1'])
            ->assertRedirectTo(site_url("titles/{$first['id']}?season=1#episodes"));
        $this->submit("titles/{$first['id']}/episodes/layout", ['view' => 'grid']);

        $this->assertSame([1, 2, 3], $this->order($this->page("titles/{$first['id']}"), $first));
        $page = $this->page("titles/{$second['id']}");
        $this->assertStringContainsString('pms-episodes-grid', $page);
        $this->assertSame([1, 2], $this->order($page, $second));
        $this->seeInDatabase('profiles', ['user_id' => $this->ana->id, 'episode_view' => 'grid', 'episode_order' => 'asc']);

        // Anything else changes nothing.
        $this->submit("titles/{$first['id']}/episodes/layout", ['view' => 'table', 'order' => 'random']);
        $this->seeInDatabase('profiles', ['user_id' => $this->ana->id, 'episode_view' => 'grid', 'episode_order' => 'asc']);
    }

    /**
     * @param array{episodes: array<string, int>} $show
     *
     * @return list<int> the episode numbers in the order of the page
     */
    private function order(string $page, array $show): array
    {
        $at = [];

        foreach ($show['episodes'] as $code => $id) {
            $at[(int) explode('x', $code)[1]] = (int) strpos($page, 'id="episode-' . $id . '"');
        }

        asort($at);

        return array_keys($at);
    }
}
