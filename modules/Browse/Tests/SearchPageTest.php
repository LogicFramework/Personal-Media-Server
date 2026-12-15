<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Services\SearchResults;
use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * Search by title, original title and actor, forgiving typos and accents
 * (BRW-01, BRW-02), within the libraries the account sees.
 *
 * @internal
 */
final class SearchPageTest extends BrowseTestCase
{
    public function testAccentsAndCaseDoNotMatter(): void
    {
        $amelie = $this->movie('Amelie');
        $this->describe($amelie['id'], ['name' => 'Le Fabuleux Destin d’Amélie Poulain']);
        $this->describe($this->movie('Stefan')['id'], ['name' => 'Ștefan cel Mare']);
        $this->movie('Harbor Lights');
        $this->watchAs($this->ana);

        $this->assertFinds('amelie', ['Le Fabuleux Destin d’Amélie Poulain']);
        $this->assertFinds('AMÉLIE', ['Le Fabuleux Destin d’Amélie Poulain']);
        $this->assertFinds('stefan', ['Ștefan cel Mare']);
        $this->assertFinds('ștefan cel', ['Ștefan cel Mare']);
        $this->assertFinds('harbór', ['Harbor Lights']);
    }

    public function testTyposAreForgiven(): void
    {
        $this->movie('Interstellar');
        $this->movie('Northbound');
        $this->movie('Quiet River');
        $this->watchAs($this->ana);

        $this->assertFinds('intersteller', ['Interstellar']);
        $this->assertFinds('intrestellar', ['Interstellar']);
        $this->assertFinds('northbund', ['Northbound']);
        $this->assertFinds('quite river', ['Quiet River']);
        $this->assertFinds('zzzzzz', []);
        $this->assertStringContainsString(esc(lang('Browse.search.nothing', ['zzzzzz'])), $this->results('search?q=zzzzzz'));
    }

    public function testASearchFloodLosesTypoToleranceButKeepsAnswering(): void
    {
        $movie = $this->movie('Interstellar');
        $this->actor($movie['id'], 'Renee Ionescu');
        $this->watchAs($this->ana);

        for ($i = 0; $i < SearchResults::TYPO_SEARCHES_PER_MINUTE; $i++) {
            $this->results('search?q=zzzz');
        }

        $this->assertFinds('intersteller', []);
        $this->assertStringNotContainsString('Renee Ionescu', $this->results('search?q=Ionesco'));
        $this->assertFinds('interstel', ['Interstellar']);
        $this->assertStringContainsString('Renee Ionescu', $this->results('search?q=ionescu'));

        // Another account has its own allowance.
        $this->watchAs($this->admin);
        $this->assertFinds('intersteller', ['Interstellar']);
    }

    public function testTheOriginalTitleIsSearchedAndEqualNamesComeFirst(): void
    {
        $this->describe($this->movie('Spirited')['id'], ['name' => 'Spirited Away', 'original_name' => 'Sen to Chihiro no kamikakushi']);
        $this->movie('Heat Wave');
        $this->movie('Heat');
        $this->watchAs($this->ana);

        $this->assertFinds('chihiro', ['Spirited Away']);
        $this->assertSame(['Heat', 'Heat Wave'], array_slice($this->names($this->results('search?q=heat')), 0, 2));
    }

    public function testResultsAreGroupedIntoShowsEpisodesAndPeople(): void
    {
        $show = $this->show('Lighthouse', ['1x1', '1x2']);
        $this->describe($show['episodes']['1x2'], ['name' => 'The Keeper Returns']);
        $movie = $this->movie('Granite');
        $this->actor($movie['id'], 'Renée Ionescu');
        $this->watchAs($this->ana);

        $this->assertFinds('lighthouse', ['Lighthouse']);

        $episodes = $this->results('search?q=keeper+returns');
        $this->assertStringContainsString(lang('Browse.search.episodes'), $episodes);
        $this->assertStringContainsString("/titles/{$show['id']}?season=1#episode-{$show['episodes']['1x2']}", $episodes);

        foreach (['renee', 'Ionesco'] as $text) {
            $people = $this->results('search?q=' . urlencode($text));
            $this->assertStringContainsString('Renée Ionescu', $people, $text);
            $this->assertStringContainsString("/titles/{$movie['id']}", $people, $text);
        }
    }

    public function testNothingOfAnotherAccountIsFound(): void
    {
        $secret = $this->movie('Hidden Orchard', $this->bobs);
        $this->actor($secret['id'], 'Secret Person');
        $this->watchAs($this->ana);

        foreach (['hidden orchard', 'secret person'] as $text) {
            $results = $this->results('search?q=' . urlencode($text));
            $this->assertStringContainsString(esc(lang('Browse.search.nothing', [$text])), $results);
            $this->assertStringNotContainsString("/titles/{$secret['id']}", $results);
        }

        $this->watchAs($this->bob);
        $this->assertFinds('hidden orchard', ['Hidden Orchard']);
        $this->assertStringContainsString('Secret Person', $this->results('search?q=secret'));
    }

    public function testShortAndHostileTextsAreHarmless(): void
    {
        $this->movie('Amber');
        $this->watchAs($this->ana);

        $this->assertStringContainsString(lang('Browse.search.hint'), $this->results('search?q=a'));

        foreach (['%%', '__', "'; DROP TABLE titles; --", '\\\\', str_repeat('x', 500), "am\0ber", '"{}"', '<<<'] as $text) {
            $this->results('search?q=' . urlencode($text));
        }

        $this->assertSame([], $this->names($this->results('search?q=' . urlencode('%%'))));
        $this->assertStringNotContainsString('<script>', $this->page('search?q=' . urlencode('<script>')));
    }

    /**
     * @param list<string> $expected movie and show names found
     */
    private function assertFinds(string $text, array $expected): void
    {
        $this->assertSame($expected, $this->names($this->results('search?q=' . urlencode($text))), $text);
    }
}
