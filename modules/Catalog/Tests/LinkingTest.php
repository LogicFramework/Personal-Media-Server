<?php

declare(strict_types=1);

namespace Modules\Catalog\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;

/**
 * Titles and their files from recognized names (T3.6, REC-01 to REC-03, REC-05).
 *
 * @internal
 */
final class LinkingTest extends CatalogTestCase
{
    public function testMoviesWithVersionsAndParts(): void
    {
        foreach (
            [
            'The Glass Harbor (2014)/The.Glass.Harbor.2014.1080p.mkv',
            'The Glass Harbor (2014)/The.Glass.Harbor.2014.720p.mkv',
            'Long Voyage (1999) cd1.avi',
            'Long Voyage (1999) cd2.avi',
            'Northbound (2003).mkv',
            'Northbound (2021).mkv',
            ] as $file
        ) {
            $this->file('movies/' . $file);
        }

        $this->catalogue($this->library());

        $this->assertSame([
            'Long Voyage (1999)'      => ['Long Voyage (1999) cd1.avi #1', 'Long Voyage (1999) cd2.avi #2'],
            'Northbound (2003)'       => ['Northbound (2003).mkv #1'],
            'Northbound (2021)'       => ['Northbound (2021).mkv #1'],
            'The Glass Harbor (2014)' => [
                'The Glass Harbor (2014)/The.Glass.Harbor.2014.1080p.mkv #1 [1080p]',
                'The Glass Harbor (2014)/The.Glass.Harbor.2014.720p.mkv #1 [720p]',
            ],
        ], $this->titles());
        $this->assertSame(['matched'], array_values(array_unique($this->states())));
    }

    public function testShowsSeasonsSpecialsAndMultiEpisodeFiles(): void
    {
        foreach (
            [
            'Quiet Orchard/Season 1/Quiet Orchard - S01E01E02.mkv',
            'Quiet Orchard/Season 1/Quiet Orchard - S01E03 - The Well.mkv',
            'Quiet Orchard/Season 2/Quiet Orchard - S02E01.mkv',
            'Quiet Orchard/Specials/Quiet Orchard - S00E01.mkv',
            ] as $file
        ) {
            $this->file('tv/' . $file);
        }

        $this->catalogue($this->shows());

        $double = 'Quiet Orchard/Season 1/Quiet Orchard - S01E01E02.mkv #1';
        $this->assertSame([
            'Quiet Orchard (-) S0E1' => ['Quiet Orchard/Specials/Quiet Orchard - S00E01.mkv #1'],
            'Quiet Orchard (-) S1E1' => [$double],
            'Quiet Orchard (-) S1E2' => [$double],
            'Quiet Orchard (-) S1E3' => ['Quiet Orchard/Season 1/Quiet Orchard - S01E03 - The Well.mkv #1'],
            'Quiet Orchard (-) S2E1' => ['Quiet Orchard/Season 2/Quiet Orchard - S02E01.mkv #1'],
        ], $this->titles());
        $this->assertSame(1, $this->db->table('titles')->where('kind', 'show')->countAllResults());
        $this->assertSame(3, $this->db->table('titles')->where('kind', 'season')->countAllResults());
        $this->seeInDatabase('titles', ['kind' => 'episode', 'name' => 'The Well', 'episode_number' => 3]);
    }

    public function testFilesWithAndWithoutTheYearBelongToOneShow(): void
    {
        $this->file('tv/Ember.S01E01.mkv');
        $library = $this->shows();
        $this->catalogue($library);

        $this->file('tv/Ember (2019)/Season 1/Ember S01E02.mkv');
        $this->catalogue($library);
        $this->file('tv/Ember.S01E03.mkv');
        $this->catalogue($library);

        $this->assertSame(1, $this->db->table('titles')->where('kind', 'show')->countAllResults());
        $this->assertSame(
            ['Ember (2019) S1E1', 'Ember (2019) S1E2', 'Ember (2019) S1E3'],
            array_keys($this->titles()),
        );
    }

    public function testDoubtfulAndUnrecognizedNamesGoToReview(): void
    {
        $this->file('tv/Harbor Lights/Harbor Lights E05.mkv');
        $this->file('tv/Harbor Lights/Season 1/holiday footage.mkv');
        $this->catalogue($this->shows());

        $assumed = $this->rows()['Harbor Lights/Harbor Lights E05.mkv'];
        $unknown = $this->rows()['Harbor Lights/Season 1/holiday footage.mkv'];
        $this->assertSame(['review', '0.5'], [$assumed['match_status'], (string) $assumed['match_confidence']]);
        $this->assertSame(['review', null], [$unknown['match_status'], $unknown['match_confidence']]);
        // The assumed season is linked and flagged; the unrecognized file is not guessed at.
        $this->assertSame(['Harbor Lights (-) S1E5' => ['Harbor Lights/Harbor Lights E05.mkv #1']], $this->titles());
    }

    public function testNamesThatDifferOnlyInAccentsAndPunctuationAreOneTitle(): void
    {
        $this->file('movies/Émile’s Café (2001).mkv');
        $this->file('movies/emiles.cafe.2001.720p.mkv');
        $this->catalogue($this->library());

        $this->assertSame(1, $this->db->table('titles')->countAllResults());
        $this->assertSame(2, $this->db->table('title_files')->countAllResults());
    }

    public function testEachLibraryHasItsOwnTitles(): void
    {
        $this->file('movies/Northbound (2003).mkv');
        $this->file('other/Northbound (2003).mkv');
        $this->catalogue($this->library());
        $this->catalogue($this->library('other', 'Other'));

        $this->assertSame(2, $this->db->table('titles')->countAllResults());
    }

    public function testLinkingNeverWritesUnderTheMediaRoot(): void
    {
        $this->file('movies/Northbound (2003).mkv');
        $this->file('tv/Ember/Season 1/Ember S01E01.mkv');
        $movies = $this->library();
        $shows  = $this->shows();
        $before = $this->media->snapshot();

        $this->catalogue($movies);
        $this->catalogue($shows);

        $this->assertSame($before, $this->media->snapshot());
    }
}
