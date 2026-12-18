<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Jobs\FetchPersonJob;

/**
 * What TMDB also says, on the pages: the status, tagline, trailer and IMDb link of a title, its
 * texts in the reader's language, similar titles, the page of an actor, the missing parts of a
 * collection and the filter by original language.
 *
 * @internal
 */
final class TmdbOnPagesTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Titles are described in English here; Romanian is the other interface language.
        config(Metadata::class)->language = 'en-US';
        \Config\Services::resetSingle('titleFacts');
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        \Config\Services::resetSingle('titleFacts');
        \Config\Services::resetSingle('titlePages');
        \Config\Services::resetSingle('personPages');
    }

    public function testAShowPageSaysWhatElseIsKnownAboutIt(): void
    {
        $show  = $this->show('Palace', ['1x1']);
        $other = $this->show('Harbour', ['1x1']);
        $gone  = $this->show('Lantern', ['1x1']);
        $bobs  = $this->show('Hidden', ['1x1'],);
        $this->describe($show['id'], ['metadata_status' => 'matched', 'tmdb_id' => 70, 'overview' => 'An empire ends.']);
        $this->describe($other['id'], ['metadata_status' => 'matched', 'tmdb_id' => 71]);
        $this->describe($gone['id'], ['metadata_status' => 'matched', 'tmdb_id' => 72]);
        $this->db->table('titles')->where('id', $bobs['id'])->update(['library_id' => $this->bobs->id, 'metadata_status' => 'matched', 'tmdb_id' => 73]);
        $this->db->table('media_files')->where('id', $gone['files']['1x1'])->update(['status' => 'missing', 'missing_since' => '2026-12-01 00:00:00']);
        $this->db->table('title_extras')->insert([
            'title_id' => $show['id'], 'tagline' => 'The last sultan.', 'status' => 'returning_series', 'original_language' => 'tr', 'origin_country' => 'TR',
            'imdb_id' => 'tt6536562', 'network' => 'TRT 1', 'next_air_date' => '2027-01-08', 'trailer_key' => 'abcDEF12345', 'fetched_at' => '2026-12-01 00:00:00+00:00',
        ]);
        $this->db->table('title_translations')->insertBatch([
            ['title_id' => $show['id'], 'locale' => 'ro', 'name' => null, 'overview' => 'Un imperiu se sfârșește.', 'tagline' => 'Ultimul sultan.'],
            ['title_id' => $show['episodes']['1x1'], 'locale' => 'ro', 'name' => 'Începutul', 'overview' => 'Totul începe.', 'tagline' => null],
        ]);

        // Recommended by TMDB: one that is here, one whose files are gone, one of another account, one nowhere.
        foreach ([72, 73, 999, 71] as $position => $record) {
            $this->db->table('title_recommendations')->insert(['title_id' => $show['id'], 'tmdb_id' => $record, 'position' => $position]);
        }

        $this->watchAs($this->ana);
        $page = $this->page("titles/{$show['id']}");

        foreach (
            ['The last sultan.', 'An empire ends.', lang('Browse.title.status.returning_series'), 'TRT 1', lang('Browse.title.nextEpisode', ['2027-01-08']),
            'https://www.youtube.com/watch?v=abcDEF12345', 'https://www.imdb.com/title/tt6536562/', lang('Browse.title.similar'), 'Harbour'] as $text
        ) {
            $this->assertStringContainsString($text, $page);
        }

        // Nothing of another site is loaded; the links open outside, without saying where from.
        $this->assertStringNotContainsString('<iframe', $page);
        $this->assertStringContainsString('rel="noopener noreferrer"', $page);
        $similar = substr($page, (int) strpos($page, 'similar-heading'));
        $this->assertStringNotContainsString('Lantern', $similar);
        $this->assertStringNotContainsString('Hidden', $similar);

        // A reader in Romanian gets the texts TMDB has in Romanian, and the rest as it is.
        $this->db->table('profiles')->where('user_id', $this->ana->id)->update(['locale' => 'ro']);
        $this->freshServices();
        $this->watchAs($this->ana);
        $page = $this->page("titles/{$show['id']}");

        foreach (['Ultimul sultan.', 'Un imperiu se sfârșește.', 'Începutul', 'Totul începe.'] as $text) {
            $this->assertStringContainsString($text, $page);
        }

        $this->assertStringNotContainsString('An empire ends.', $page);
    }

    public function testTheApiGivesTheSameAndTheEpisodesInTheReadersLanguage(): void
    {
        $show = $this->show('Palace', ['1x1']);
        $this->describe($show['id'], ['metadata_status' => 'matched', 'tmdb_id' => 70]);
        $this->db->table('title_extras')->insert(['title_id' => $show['id'], 'status' => 'ended', 'network' => 'TRT 1', 'fetched_at' => '2026-12-01 00:00:00+00:00']);
        $this->db->table('title_translations')->insert(['title_id' => $show['episodes']['1x1'], 'locale' => 'ro', 'name' => 'Începutul', 'overview' => null, 'tagline' => null]);
        $token = $this->device($this->ana);

        $details = $this->json($this->bearer($token, 'GET', "api/v1/titles/{$show['id']}"));
        $this->assertSame(['ended', 'TRT 1', null], [$details['status'], $details['network'], $details['trailer_url']]);
        $this->assertDocumented($details, 'ShowDetails');

        // In the language of the account, as its pages are.
        $children = "api/v1/titles/{$show['seasons'][1]}/children";
        $this->assertNotSame('Începutul', $this->json($this->bearer($token, 'GET', $children))['data'][0]['name']);
        $this->db->table('profiles')->where('user_id', $this->ana->id)->update(['locale' => 'ro']);
        $this->freshServices();
        $this->assertSame('Începutul', $this->json($this->bearer($token, 'GET', $children))['data'][0]['name']);
    }

    public function testAnActorHasAPageWithTheTitlesTheAccountMaySee(): void
    {
        config(Metadata::class)->tmdbToken = 'fake-token-for-tests-0123456789';
        $amber = $this->movie('Amber');
        $dune  = $this->movie('Dune', $this->bobs);
        $this->actor($amber['id'], 'Ana Pop', 'The Keeper');
        $this->actor($dune['id'], 'Ana Pop', 'A Stranger');
        $this->actor($dune['id'], 'Only There');
        $person = (int) $this->db->table('people')->where('name', 'Ana Pop')->get()->getRow()->id;
        $hidden = (int) $this->db->table('people')->where('name', 'Only There')->get()->getRow()->id;
        $this->db->table('jobs')->truncate();

        $this->watchAs($this->ana);
        $this->assertStringContainsString("/people/{$person}", $this->page("titles/{$amber['id']}"));
        $page = $this->page("people/{$person}");

        foreach (['Ana Pop', 'Amber', 'The Keeper', lang('Browse.person.jobs.actor'), lang('Browse.person.pending')] as $text) {
            $this->assertStringContainsString($text, $page);
        }

        $this->assertStringNotContainsString('Dune', $page);
        $this->assertStringNotContainsString('A Stranger', $page);
        // The record is asked for once, by a job; the page itself asks TMDB nothing.
        $this->page("people/{$person}");
        $this->assertSame(
            [['type' => FetchPersonJob::TYPE, 'payload' => '{"person_id":' . $person . '}']],
            array_map(static fn (array $job): array => ['type' => $job['type'], 'payload' => $job['payload']], $this->db->table('jobs')->get()->getResultArray()),
        );

        // Someone credited only where the account may not look, and nobody at all.
        $this->assertNotFound("people/{$hidden}");
        $this->assertNotFound('people/999999');

        // Once fetched, the biography is shown in the reader's language when there is one.
        $this->db->table('people')->where('id', $person)->update([
            'biographies' => json_encode(['en' => 'An actor.', 'ro' => 'O actriță.']), 'birthday' => '1980-02-03', 'place_of_birth' => 'Cluj',
            'details_fetched_at' => gmdate('Y-m-d H:i:sP'),
        ]);
        $page = $this->page("people/{$person}");
        $this->assertStringContainsString('An actor.', $page);
        $this->assertStringContainsString(lang('Browse.person.born', ['1980-02-03']), $page);
        $this->assertStringNotContainsString(lang('Browse.person.pending'), $page);

        $token   = $this->device($this->ana);
        $details = $this->json($this->bearer($token, 'GET', "api/v1/people/{$person}"));
        $this->assertDocumented($details, 'PersonDetails');
        $this->assertSame(['Ana Pop', 'An actor.', ['actor'], ['Amber'], ['The Keeper']], [
            $details['name'], $details['biography'], $details['jobs'], array_column($details['titles'], 'name'), array_column($details['titles'], 'character'),
        ]);
        $this->bearer($token, 'GET', "api/v1/people/{$hidden}")->assertStatus(404);
    }

    public function testACollectionNamesItsReleasedPartsThatAreNotOnTheServer(): void
    {
        $first = $this->movie('Stone One');
        $this->describe($first['id'], ['metadata_status' => 'matched', 'tmdb_id' => 501]);
        $collection = $this->collection('Stones', [$first['id']]);
        $this->db->table('collection_parts')->insertBatch([
            ['collection_id' => $collection, 'tmdb_id' => 501, 'name' => 'Stone One', 'release_date' => '2001-01-01'],
            ['collection_id' => $collection, 'tmdb_id' => 502, 'name' => 'Stone Two', 'release_date' => '2003-05-06'],
            ['collection_id' => $collection, 'tmdb_id' => 503, 'name' => 'Stone Three', 'release_date' => '2999-01-01'],
            ['collection_id' => $collection, 'tmdb_id' => 504, 'name' => 'Stone Untitled', 'release_date' => null],
        ]);

        $this->watchAs($this->ana);
        $page = $this->page("collections/{$collection}");
        $this->assertStringContainsString(lang('Browse.collection.missing', [1]), $page);
        $this->assertStringContainsString('Stone Two', $page);
        // Not released yet, or without a date: nothing to look for.
        $this->assertStringNotContainsString('Stone Three', $page);
        $this->assertStringNotContainsString('Stone Untitled', $page);

        $details = $this->json($this->bearer($this->device($this->ana), 'GET', "api/v1/collections/{$collection}"));
        $this->assertSame([['name' => 'Stone Two', 'release_date' => '2003-05-06']], $details['missing']);
        $this->assertDocumented($details, 'CollectionDetails');
    }

    public function testTheListsFilterByTheLanguageATitleWasMadeIn(): void
    {
        $turkish = $this->show('Palace', ['1x1']);
        $english = $this->show('Harbour', ['1x1']);
        $drama   = $this->genre($turkish['id'], 'Drama');
        $this->genre($english['id'], 'Drama');

        foreach ([[$turkish, 'tr'], [$english, 'en']] as [$show, $language]) {
            $this->db->table('title_extras')->insert(['title_id' => $show['id'], 'original_language' => $language, 'fetched_at' => '2026-12-01 00:00:00+00:00']);
        }

        $this->watchAs($this->ana);
        $this->assertSame(['Palace'], $this->names($this->results('shows?language=tr')));
        $this->assertSame(['Palace'], $this->names($this->results("shows?language=tr&genre={$drama}")));
        $this->assertSame([], $this->names($this->results('shows?language=de')));
        $this->assertSame(['Harbour', 'Palace'], $this->names($this->results('shows?language=TR;DROP')));
        // Offered by name, in the language of the reader.
        $this->assertStringContainsString('<option value="tr"', $this->page('shows'));
        $this->assertStringContainsString('Turkish', $this->page('shows'));
    }
}
