<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Metadata\Jobs\FetchRequest;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * What NFO files next to media say decides recognition (REC-08): a record number is the
 * record, a title and year are what is searched for, episode numbers are the episodes, a
 * person's decision still comes first (REC-07), and without TMDB the NFO describes the title
 * (MET-06). TMDB is a fake throughout.
 *
 * @internal
 */
final class NfoRecognitionTest extends CatalogTestCase
{
    private FakeTmdb $tmdb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmdb = new FakeTmdb($this->media->path . '/cache');
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();

        parent::tearDown();
    }

    public function testATmdbNumberIsTheRecordWithoutASearchOrAReview(): void
    {
        $this->file('movies/Some.Cut.2160p.mkv');
        $this->file('movies/Some.Cut.2160p.nfo', '<?xml version="1.0" encoding="UTF-8"?><movie><title>Matrix</title><uniqueid type="tmdb" default="true">603</uniqueid><uniqueid type="imdb">tt0133093</uniqueid></movie>');
        $this->tmdb->movie(603, 'The Matrix', '1999-03-31');
        unset($this->tmdb->api->routes['search/movie']);
        $before = $this->media->snapshot();

        $this->catalogue($this->library());

        $movie = $this->movie();
        $this->assertSame(['matched', 603, 'The Matrix', 'Matrix'], [$movie['metadata_status'], (int) $movie['tmdb_id'], $movie['name'], $movie['recognized_name']]);
        $this->assertNotContains('search/movie', $this->tmdb->api->paths);
        $this->assertNotContains('find/tt0133093', $this->tmdb->api->paths);
        $this->assertSame(0, service('reviewQueue')->count());
        $this->assertSame(['Some.Cut.2160p.mkv' => 'matched'], $this->states());
        // The media folder is only read (rule 1).
        $root = fn (array $snapshot): array => array_filter($snapshot, fn (string $path): bool => str_starts_with($path, $this->root), ARRAY_FILTER_USE_KEY);
        $this->assertSame($root($before), $root($this->media->snapshot()));
    }

    public function testAnImdbAddressIsFoundThroughFind(): void
    {
        $this->file('movies/Unknown Rip/rip.mkv');
        $this->file('movies/Unknown Rip/movie.nfo', "https://www.imdb.com/title/tt0133093/\n");
        $this->tmdb->movie(603, 'The Matrix', '1999-03-31');
        $this->tmdb->api->routes['find/tt0133093'] = ['movie_results' => [Fixtures::searchMovie(603, 'The Matrix', '1999-03-31')], 'tv_results' => []];
        unset($this->tmdb->api->routes['search/movie']);

        $this->catalogue($this->library());

        $this->assertSame(['matched', 603], [$this->movie()['metadata_status'], (int) $this->movie()['tmdb_id']]);
        $this->assertSame('imdb_id', $this->query('find/tt0133093')['external_source']);
        $this->assertNotContains('search/movie', $this->tmdb->api->paths);
    }

    public function testAShowIsFoundByTheTvdbNumberOfItsNfo(): void
    {
        $this->file('tv/GoT/tvshow.nfo', '<tvshow><title>Game of Thrones</title><year>2011</year><uniqueid type="tvdb" default="true">121361</uniqueid></tvshow>');
        $this->file('tv/GoT/Season 1/GoT - S01E01.mkv');
        $this->tmdb->api->routes['find/121361'] = ['movie_results' => [], 'tv_results' => [Fixtures::searchShow(1399, 'Game of Thrones', '2011-04-17')]];
        $this->tmdb->api->routes['tv/1399']     = Fixtures::show();
        $this->tmdb->picture('w500/poster.jpg');

        $this->catalogue($this->shows());

        $show = $this->db->table('titles')->where('kind', 'show')->get()->getRowArray();
        $this->assertSame(['matched', 1399, 2011], [$show['metadata_status'], (int) $show['tmdb_id'], (int) $show['year']]);
        $this->assertSame('tvdb_id', $this->query('find/121361')['external_source']);
        $this->assertNotContains('search/tv', $this->tmdb->api->paths);
    }

    public function testTheTitleAndYearOfAnNfoAreSearchedForInsteadOfTheFileName(): void
    {
        $this->file('movies/Disc 1/VTS_01_1.mkv');
        $this->file('movies/Disc 1/VTS_01_1.nfo', '<movie><title>Star Wars</title><premiered>1977-05-25</premiered></movie>');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');

        $this->catalogue($this->library());

        $movie = $this->movie();
        $this->assertSame(['Star Wars', 1977, 'matched', 11], [$movie['recognized_name'], (int) $movie['year'], $movie['metadata_status'], (int) $movie['tmdb_id']]);
        $this->assertSame(['Star Wars', '1977'], [$this->query('search/movie')['query'], $this->query('search/movie')['year'] ?? $this->query('search/movie')['primary_release_year'] ?? null]);
    }

    public function testANumberTmdbDoesNotKnowIsPassedOverForASearch(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->file('movies/Star Wars (1977).nfo', '<movie><title>Star Wars</title><year>1977</year><tmdbid>999999</tmdbid></movie>');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');

        $this->catalogue($this->library());

        $this->assertContains('movie/999999', $this->tmdb->api->paths);
        $this->assertSame(['matched', 11], [$this->movie()['metadata_status'], (int) $this->movie()['tmdb_id']]);
    }

    public function testEpisodeNumbersOfAnNfoReplaceThoseOfTheFileName(): void
    {
        FakeTmdb::reset();
        $this->file('tv/Thrones/tvshow.nfo', '<tvshow><title>Game of Thrones</title><year>2011</year></tvshow>');
        $this->file('tv/Thrones/Season 1/Thrones - S01E05.mkv');
        $this->file('tv/Thrones/Season 1/Thrones - S01E05.nfo', '<episodedetails><title>The Wolf</title><season>2</season><episode>7</episode></episodedetails>');
        $this->file('tv/Thrones/Season 1/Thrones - S01E08.mkv');
        $this->file(
            'tv/Thrones/Season 1/Thrones - S01E08.nfo',
            '<?xml version="1.0"?><episodedetails><season>3</season><episode>2</episode></episodedetails>'
            . '<?xml version="1.0"?><episodedetails><season>3</season><episode>1</episode></episodedetails>',
        );
        // Not a season the NFO can tell: the file name's numbers stay.
        $this->file('tv/Thrones/Season 1/Thrones - S01E09.mkv');
        $this->file('tv/Thrones/Season 1/Thrones - S01E09.nfo', '<episodedetails><title>Baelor</title></episodedetails>');

        $this->catalogue($this->shows());

        $this->assertSame([
            'Game of Thrones (2011) S1E9' => ['Thrones/Season 1/Thrones - S01E09.mkv #1'],
            'Game of Thrones (2011) S2E7' => ['Thrones/Season 1/Thrones - S01E05.mkv #1'],
            'Game of Thrones (2011) S3E1' => ['Thrones/Season 1/Thrones - S01E08.mkv #1'],
            'Game of Thrones (2011) S3E2' => ['Thrones/Season 1/Thrones - S01E08.mkv #1'],
        ], $this->titles());
        $this->assertSame('The Wolf', $this->db->table('titles')->where(['kind' => 'episode', 'episode_number' => 7])->get()->getRowArray()['name']);
        $this->assertSame(['matched', 'matched', 'matched'], array_values($this->states()));
    }

    /**
     * A media manager that could not identify a season folder writes its release name into
     * tvshow.nfo, without any record number. That is no title: the file name's stands.
     */
    public function testAReleaseNameInAnNfoWithoutIdsDoesNotNameTheShow(): void
    {
        FakeTmdb::reset();
        $s01 = 'tv/Dirilish.Ertugrul/Dirilis.Ertugrul.S01.720p.NF.WEB-DL.DDP2.0.H.264-MZABI';
        $s03 = 'tv/Dirilish.Ertugrul/Dirilis.Ertugrul.S03.720p.NF.WEB-DL.DDP2.0.x264-MZABI';
        $this->file($s01 . '/tvshow.nfo', '<tvshow><title>Dirilis Ertugrul S01 720p NF WEB-DL DDP2 0.H</title><plot>Release notes.</plot></tvshow>');
        $this->file($s01 . '/Dirilis.Ertugrul.S01E01.720p.NF.WEB-DL.DDP2.0.H.264-MZABI.mkv');
        // A movie NFO named after the episode's release, as the same managers leave them, is no title either.
        $this->file($s01 . '/Dirilis.Ertugrul.S01E01.720p.NF.WEB-DL.DDP2.0.H.264-MZABI.nfo', '<movie><title>Dirilis.Ertugrul.S01E01</title><year>2018</year></movie>');
        // The same manager's identified season keeps its title.
        $this->file($s03 . '/tvshow.nfo', '<tvshow><title>Putere și glorie</title><year>2014</year><uniqueid type="tmdb" default="true">66017</uniqueid></tvshow>');
        $this->file($s03 . '/Dirilis.Ertugrul.S03E01.720p.NF.WEB-DL.DDP2.0.x264-MZABI.mkv');

        $this->catalogue($this->shows());

        $this->assertSame([
            'Dirilis Ertugrul (-) S1E1' => ['Dirilish.Ertugrul/Dirilis.Ertugrul.S01.720p.NF.WEB-DL.DDP2.0.H.264-MZABI/Dirilis.Ertugrul.S01E01.720p.NF.WEB-DL.DDP2.0.H.264-MZABI.mkv #1 [720p]'],
            'Putere și glorie (2014) S3E1' => ['Dirilish.Ertugrul/Dirilis.Ertugrul.S03.720p.NF.WEB-DL.DDP2.0.x264-MZABI/Dirilis.Ertugrul.S03E01.720p.NF.WEB-DL.DDP2.0.x264-MZABI.mkv #1 [720p]'],
        ], $this->titles());
        $this->assertNull($this->db->table('titles')->where(['kind' => 'show', 'name' => 'Dirilis Ertugrul'])->get()->getRowArray()['recognized_overview']);
    }

    /** With a record number, whoever wrote the NFO identified the title, whatever its name says. */
    public function testAnNfoWithARecordNumberNamesTheShowEvenWithAReleaseName(): void
    {
        FakeTmdb::reset();
        $this->file('tv/Some.Show.S01.1080p.WEB-DL/tvshow.nfo', '<tvshow><title>Some Show S01 1080p WEB-DL</title><uniqueid type="tvdb">121361</uniqueid></tvshow>');
        $this->file('tv/Some.Show.S01.1080p.WEB-DL/Some.Show.S01E01.1080p.WEB-DL.mkv');

        $this->catalogue($this->shows());

        $this->assertSame(['Some Show S01 1080p WEB-DL (-) S1E1'], array_keys($this->titles()));
    }

    public function testWithoutTmdbTheNfoDescribesTheTitle(): void
    {
        FakeTmdb::reset();
        $this->file('movies/mtrx.mkv');
        $this->file('movies/mtrx.nfo', "\xEF\xBB\xBF<movie><title>The Matrix</title><year>1999</year><plot>A hacker learns the truth.</plot><tmdbid>603</tmdbid></movie>");

        $this->catalogue($this->library());

        $movie = $this->movie();
        $this->assertSame(['The Matrix', 1999, 'A hacker learns the truth.'], [$movie['name'], (int) $movie['year'], $movie['overview']]);
        $this->assertSame('pending', $movie['metadata_status']);

        // With TMDB, its description replaces the NFO's; forgetting it brings the NFO's back.
        $this->tmdb = new FakeTmdb($this->media->path . '/cache');
        $this->tmdb->movie(603, 'The Matrix', '1999-03-31');
        $this->lookUp();
        $this->assertSame(['matched', 'A farm boy leaves home.'], [$this->movie()['metadata_status'], $this->movie()['overview']]);

        service('catalogCorrection')->automatic((int) $movie['id']);
        $this->assertSame('A hacker learns the truth.', $this->movie()['overview']);
    }

    public function testTheRatingOfAnNfoStandsInWhereTmdbHasNone(): void
    {
        FakeTmdb::reset();
        $library = $this->library();
        $this->file('movies/mtrx.mkv');
        $this->file('movies/mtrx.nfo', '<movie><title>The Matrix</title><year>1999</year><mpaa>Rated R</mpaa><tmdbid>603</tmdbid></movie>');
        $this->catalogue($library);
        $this->assertSame(['R', 17], $this->rating());

        // TMDB knows the movie but not its rating; then forgetting TMDB, too, leaves the NFO's.
        $this->tmdb = new FakeTmdb($this->media->path . '/cache');
        $this->tmdb->movie(603, 'The Matrix', '1999-03-31');
        $this->tmdb->api->routes['movie/603']['release_dates'] = ['results' => []];
        $this->lookUp();
        $this->assertSame('matched', $this->movie()['metadata_status']);
        $this->assertSame(['R', 17], $this->rating());

        service('catalogCorrection')->automatic((int) $this->movie()['id']);
        $this->assertSame(['R', 17], $this->rating());

        // A changed NFO is read again; a rating set by hand stays.
        $this->file('movies/mtrx.nfo', '<movie><title>The Matrix</title><year>1999</year><mpaa>DE:FSK 16</mpaa></movie>', 10);
        $this->catalogue($library);
        $this->assertSame(['FSK 16', 16], $this->rating());

        service('catalogCorrection')->rate((int) $this->movie()['id'], 'PG', null);
        $this->file('movies/mtrx.nfo', '<movie><title>The Matrix</title><year>1999</year><mpaa>R</mpaa></movie>', 20);
        $this->catalogue($library);
        $this->assertSame(['PG', 10], $this->rating());
    }

    public function testTheRatingOfTmdbWinsOverTheNfo(): void
    {
        $this->file('movies/Matrix.mkv');
        $this->file('movies/Matrix.nfo', '<movie><title>The Matrix</title><mpaa>G</mpaa><tmdbid>603</tmdbid></movie>');
        $this->tmdb->movie(603, 'The Matrix', '1999-03-31');
        $this->tmdb->api->routes['movie/603']['release_dates'] = ['results' => [['iso_3166_1' => 'US', 'release_dates' => [['certification' => 'R', 'type' => 3]]]]];

        $this->catalogue($this->library());

        $this->assertSame(['R', 17], $this->rating());
    }

    public function testAChangedNfoDoesNotReplaceTmdbsRatingThatWasTheSame(): void
    {
        $library = $this->library();
        $this->file('movies/Matrix.mkv');
        $this->file('movies/Matrix.nfo', '<movie><title>The Matrix</title><mpaa>R</mpaa><tmdbid>603</tmdbid></movie>');
        $this->tmdb->movie(603, 'The Matrix', '1999-03-31');
        $this->tmdb->api->routes['movie/603']['release_dates'] = ['results' => [['iso_3166_1' => 'US', 'release_dates' => [['certification' => 'R', 'type' => 3]]]]];
        $this->catalogue($library);
        $this->assertSame('matched', $this->movie()['metadata_status']);
        $this->assertSame(['R', 17], $this->rating());

        // Without a new answer of TMDB, which would hide a wrong rating again.
        FakeTmdb::reset();
        $this->file('movies/Matrix.nfo', '<movie><title>The Matrix</title><mpaa>G</mpaa><tmdbid>603</tmdbid></movie>', 10);
        $this->catalogue($library);
        $this->assertSame('G', $this->movie()['recognized_rating']);
        $this->assertSame(['R', 17], $this->rating());

        // Once TMDB's is discarded the file's is the one shown, and follows the file.
        service('catalogCorrection')->automatic((int) $this->movie()['id']);
        $this->assertSame(['G', 0], $this->rating());
        $this->file('movies/Matrix.nfo', '<movie><title>The Matrix</title><mpaa>PG</mpaa><tmdbid>603</tmdbid></movie>', 20);
        $this->catalogue($library);
        $this->assertSame(['PG', 10], $this->rating());
    }

    public function testARatingLeavesWithTheMovieItWasFor(): void
    {
        FakeTmdb::reset();
        $library = $this->library();
        $this->file('movies/a.mkv');
        $this->file('movies/a.nfo', '<movie><title>Quiet Film</title><year>2001</year><mpaa>G</mpaa></movie>');
        $this->catalogue($library);
        $this->assertSame(['G', 0], $this->rating());

        $this->file('movies/a.nfo', '<movie><title>Loud Film</title><year>2002</year></movie>', 10);
        $this->catalogue($library);
        $this->assertSame('Loud Film', $this->movie()['name']);
        $this->assertSame([null, null], $this->rating());
    }

    public function testAShowIsRatedByItsNfoAndNotByAnEpisodes(): void
    {
        FakeTmdb::reset();
        $this->file('tv/Lost/tvshow.nfo', '<tvshow><title>Lost</title><mpaa>TV-14</mpaa></tvshow>');
        $this->file('tv/Lost/Lost.S01E01.mkv');
        $this->file('tv/Lost/Lost.S01E01.nfo', '<episodedetails><season>1</season><episode>1</episode><mpaa>TV-MA</mpaa></episodedetails>');

        $this->catalogue($this->shows());

        $show = $this->db->table('titles')->where('kind', 'show')->get()->getRowArray();
        $this->assertSame(['TV-14', 14], [$show['content_rating'], (int) $show['rating_age']]);
        $this->assertSame(0, $this->db->table('titles')->where('kind', 'episode')->where('content_rating IS NOT NULL')->countAllResults());
    }

    public function testAPersonsChoiceWinsOverTheNfo(): void
    {
        $library = $this->library();
        $this->file('movies/Matrix.mkv');
        $this->file('movies/Matrix.nfo', '<movie><title>The Matrix</title><plot>From the NFO.</plot><tmdbid>603</tmdbid></movie>');
        $this->tmdb->movie(603, 'The Matrix', '1999-03-31');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->catalogue($library);
        $id = (int) $this->movie()['id'];

        // A person says it is another record and writes its description.
        service('titleCorrections')->choose($id, 11);
        service('catalogCorrection')->edit($id, null, 'Written by a person.');
        $this->lookUp();
        $this->assertSame(11, (int) $this->movie()['tmdb_id']);

        // The NFO changes: the file stays where the person put it, and so does the record.
        $this->file('movies/Matrix.nfo', '<movie><title>The Matrix Reloaded</title><plot>Changed.</plot><tmdbid>604</tmdbid></movie>', 10);
        $this->catalogue($library);
        $this->lookUp();

        $movie = $this->movie();
        $this->assertSame([11, 'Written by a person.'], [(int) $movie['tmdb_id'], $movie['overview']]);
        $this->assertSame(['Matrix.mkv' => 'manual'], $this->states());
        $this->assertNotContains('movie/604', $this->tmdb->api->paths);
        $this->assertSame(1, $this->db->table('titles')->where('kind', 'movie')->countAllResults());
    }

    public function testTheFilePageShowsTheNfoAndItsIds(): void
    {
        FakeTmdb::reset();
        $this->file('tv/Lost/tvshow.nfo', '<tvshow><title>Lost</title><uniqueid type="tvdb">73739</uniqueid><uniqueid type="imdb">tt0411008</uniqueid></tvshow>');
        $this->file('tv/Lost/Lost.S01E01.mkv');
        $this->file('tv/Lost/Lost.S01E01.nfo', '<!DOCTYPE x><episodedetails/>');
        $this->catalogue($this->shows());
        $file = service('fileMatching')->file((int) array_values($this->rows())[0]['id']);

        $this->assertNotNull($file);
        $this->assertSame(['Lost/Lost.S01E01.nfo', null, 'dtd'], [$file->nfo?->relativePath, $file->nfo?->info, $file->nfo?->problem]);
        $this->assertSame(['Lost/tvshow.nfo', 73739, 'tt0411008'], [$file->showNfo?->relativePath, $file->showNfo?->info?->tvdbId, $file->showNfo?->info?->imdbId]);

        $html = view('Modules\Catalog\Views\admin\file', ['file' => $file, 'played' => []], ['saveData' => false]);
        $this->assertStringContainsString('Lost/tvshow.nfo', $html);
        $this->assertStringContainsString('IMDb tt0411008 · TVDB 73739', $html);
        $this->assertStringContainsString(esc(lang('Catalog.correction.nfo.problems.dtd')), $html);
    }

    /**
     * @phpstan-impure
     *
     * @return array{string|null, int|null} label and age of the movie
     */
    private function rating(): array
    {
        $movie = $this->movie();

        return [$movie['content_rating'], $movie['rating_age'] === null ? null : (int) $movie['rating_age']];
    }

    private function lookUp(): void
    {
        FetchRequest::push();
        $this->runJobs();
    }

    /**
     * @return array<string, mixed>
     */
    private function movie(): array
    {
        return $this->db->table('titles')->where('kind', 'movie')->get()->getRowArray();
    }

    /**
     * @return array<string, mixed> the query of the last request to TMDB for this path
     */
    private function query(string $path): array
    {
        foreach (array_reverse($this->tmdb->api->sent) as $options) {
            $url = (string) $options[CURLOPT_URL];

            if (str_contains($url, '/3/' . $path . '?')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return $query;
            }
        }

        $this->fail("No request for {$path}.");
    }
}
