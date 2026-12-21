<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Nfo\NfoEpisode;
use Modules\Library\Nfo\NfoException;
use Modules\Library\Nfo\NfoInfo;
use Modules\Library\Nfo\NfoKind;
use Modules\Library\Nfo\NfoParser;
use Modules\Library\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Reading NFO files as tinyMediaManager, Kodi, Jellyfin, Emby, Radarr and Sonarr write
 * them, and refusing what could be harmful (REC-08, docs/SECURITY.md).
 *
 * @internal
 */
final class NfoParserTest extends CIUnitTestCase
{
    public function testReadsATinyMediaManagerMovie(): void
    {
        $info = $this->parse(<<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes" ?>
            <!--created on 2024-02-11 18:20:31 - tinyMediaManager 5.0.1-->
            <movie>
              <title>The Matrix</title>
              <originaltitle>The Matrix</originaltitle>
              <sorttitle/>
              <ratings>
                <rating default="false" max="10" name="imdb"><value>8.7</value><votes>2000000</votes></rating>
              </ratings>
              <year>1999</year>
              <outline/>
              <plot>Set in the 22nd century, The Matrix tells the story of a computer hacker.

            He joins a group of underground insurgents.</plot>
              <id>tt0133093</id>
              <tmdbid>603</tmdbid>
              <uniqueid default="false" type="tmdb">603</uniqueid>
              <uniqueid default="true" type="imdb">tt0133093</uniqueid>
              <premiered>1999-03-30</premiered>
              <set><name>The Matrix Collection</name></set>
              <fileinfo><streamdetails><video><codec>h264</codec></video></streamdetails></fileinfo>
            </movie>
            XML);

        $this->assertSame(NfoKind::Movie, $info->kind);
        $this->assertSame([603, 'tt0133093', null], [$info->tmdbId, $info->imdbId, $info->tvdbId]);
        $this->assertSame(['The Matrix', 'The Matrix', 1999], [$info->title, $info->originalTitle, $info->year]);
        $this->assertSame("Set in the 22nd century, The Matrix tells the story of a computer hacker.\n\nHe joins a group of underground insurgents.", $info->plot);
        $this->assertSame([], $info->episodes);
    }

    public function testReadsAKodiShowWithItsTvdbNumber(): void
    {
        $info = $this->parse(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <tvshow>
                <title>Breaking Bad</title>
                <showtitle>Breaking Bad</showtitle>
                <plot>A chemistry teacher turns to crime.</plot>
                <premiered>2008-01-20</premiered>
                <uniqueid type="tvdb" default="true">81189</uniqueid>
                <uniqueid type="imdb">tt0903747</uniqueid>
                <uniqueid type="tmdb">1396</uniqueid>
                <episodeguide>{"tvdb": "81189", "tmdb": "1396"}</episodeguide>
            </tvshow>
            XML);

        $this->assertSame(NfoKind::Show, $info->kind);
        $this->assertSame([1396, 'tt0903747', 81189], [$info->tmdbId, $info->imdbId, $info->tvdbId]);
        $this->assertSame(['Breaking Bad', 2008], [$info->title, $info->year]);
    }

    public function testAnOldShowNfoGivesItsTvdbNumberAsId(): void
    {
        $info = $this->parse('<tvshow><title>Lost</title><id>73739</id><year>2004</year></tvshow>');

        $this->assertSame([null, null, 73739], [$info->tmdbId, $info->imdbId, $info->tvdbId]);
    }

    public function testTheDefaultIdOfATypeComesFirst(): void
    {
        $info = $this->parse('<movie><uniqueid type="tmdb">1</uniqueid><uniqueid type="tmdb" default="true">603</uniqueid></movie>');

        $this->assertSame(603, $info->tmdbId);
    }

    public function testReadsAJellyfinEpisode(): void
    {
        $info = $this->parse(<<<'XML'
            <?xml version="1.0" encoding="utf-8" standalone="yes"?>
            <episodedetails>
              <plot>Walter makes a decision.</plot>
              <lockdata>false</lockdata>
              <dateadded>2023-01-01 10:00:00</dateadded>
              <title>Pilot</title>
              <year>2008</year>
              <showtitle>Breaking Bad</showtitle>
              <episode>1</episode>
              <season>1</season>
              <aired>2008-01-20</aired>
              <uniqueid type="tvdb">349232</uniqueid>
            </episodedetails>
            XML);

        $this->assertSame(NfoKind::Episode, $info->kind);
        $this->assertEquals([new NfoEpisode(1, 1, 'Pilot')], $info->episodes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function multiEpisodeFiles(): iterable
    {
        $first  = '<episodedetails><title>Part One</title><season>2</season><episode>5</episode></episodedetails>';
        $second = '<episodedetails><title>Part Two</title><season>2</season><episode>6</episode></episodedetails>';

        yield 'concatenated, as Kodi writes them' => ["<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n{$first}\n<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n{$second}\n"];
        yield 'in a wrapper' => ["<?xml version=\"1.0\"?>\n<xbmcmultiepisode>{$first}{$second}</xbmcmultiepisode>"];
    }

    #[DataProvider('multiEpisodeFiles')]
    public function testReadsEveryEpisodeOfAMultiEpisodeFile(string $content): void
    {
        $info = $this->parse($content);

        $this->assertSame(NfoKind::Episode, $info->kind);
        $this->assertEquals([new NfoEpisode(2, 5, 'Part One'), new NfoEpisode(2, 6, 'Part Two')], $info->episodes);
    }

    /**
     * @return iterable<string, array{string, NfoKind, int|null, string|null, int|null}>
     */
    public static function addresses(): iterable
    {
        yield 'a TMDB movie' => ["https://www.themoviedb.org/movie/603-the-matrix\n", NfoKind::Movie, 603, null, null];
        yield 'a TMDB show' => ['https://www.themoviedb.org/tv/1396', NfoKind::Show, 1396, null, null];
        yield 'an IMDb page' => ["https://www.imdb.com/title/tt0133093/\r\n", NfoKind::Link, null, 'tt0133093', null];
        yield 'a TheTVDB page' => ['http://thetvdb.com/?tab=series&id=81189', NfoKind::Show, null, null, 81189];
    }

    #[DataProvider('addresses')]
    public function testReadsTheAddressOfARecordAlone(string $content, NfoKind $kind, ?int $tmdb, ?string $imdb, ?int $tvdb): void
    {
        $info = $this->parse($content);

        $this->assertSame([$kind, $tmdb, $imdb, $tvdb], [$info->kind, $info->tmdbId, $info->imdbId, $info->tvdbId]);
        $this->assertNull($info->title);
    }

    public function testAnAddressAfterTheDocumentFillsInWhatItLacks(): void
    {
        $info = $this->parse("<movie><title>The Matrix</title></movie>\nhttps://www.imdb.com/title/tt0133093/");

        $this->assertSame(['The Matrix', 'tt0133093'], [$info->title, $info->imdbId]);
    }

    public function testReadsAByteOrderMarkAndOtherEncodings(): void
    {
        $this->assertSame('Amélie', $this->parse("\xEF\xBB\xBF<movie><title>Amélie</title></movie>")->title);
        $this->assertSame('Amélie', $this->parse("\xFF\xFE" . mb_convert_encoding('<movie><title>Amélie</title></movie>', 'UTF-16LE', 'UTF-8'))->title);
        // Declared as Latin-1 and written so.
        $this->assertSame('Amélie', $this->parse("<?xml version=\"1.0\" encoding=\"ISO-8859-1\"?>\n<movie><title>Am\xE9lie</title></movie>")->title);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusable(): iterable
    {
        yield 'broken XML' => ['<movie><title>The Matrix</titel><year>1999</movie>', NfoException::NOT_NFO];
        yield 'plain text' => ["Release notes\nRipped by somebody\n", NfoException::NOT_NFO];
        yield 'empty' => ['', NfoException::NOT_NFO];
        yield 'too large' => ['<movie><plot>' . str_repeat('x', NfoParser::MAX_BYTES) . '</plot></movie>', NfoException::TOO_LARGE];
        yield 'a document type' => ['<!DOCTYPE movie><movie><title>A</title></movie>', NfoException::DTD];
    }

    #[DataProvider('unusable')]
    public function testRefusesWhatCannotBeRead(string $content, string $reason): void
    {
        try {
            $this->parse($content);
            $this->fail('Read an unusable NFO.');
        } catch (NfoException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function testAnExternalEntityIsNeverResolved(): void
    {
        $media  = new TemporaryDirectory();
        $secret = $media->file('secret.txt', 'top-secret-value');

        try {
            foreach (
                [
                "<?xml version=\"1.0\"?>\n<!DOCTYPE movie [<!ENTITY xxe SYSTEM \"file://{$secret}\">]>\n<movie><title>&xxe;</title></movie>",
                "<?xml version=\"1.0\"?>\n<!DOCTYPE movie SYSTEM \"http://127.0.0.1:9/evil.dtd\">\n<movie><title>&xxe;</title></movie>",
                // Billion laughs.
                '<!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;">]><movie><title>&lol2;</title></movie>',
                // Without a document type the entity is unknown, and stays unread.
                "<movie><title>&xxe;</title></movie>\nhttps://www.themoviedb.org/movie/603",
                ] as $content
            ) {
                $info = null;

                try {
                    $info = $this->parse($content);
                    $this->assertNull($info->title);
                    $this->assertSame(603, $info->tmdbId);
                } catch (NfoException $e) {
                    $this->assertSame(NfoException::DTD, $e->reason);
                }

                $this->assertStringNotContainsString('top-secret-value', serialize($info));
            }
        } finally {
            $media->remove();
        }
    }

    public function testNumbersOutOfRangeAreLeftOut(): void
    {
        $info = $this->parse('<movie><title>X</title><year>99999</year><tmdbid>-4</tmdbid><imdbid>tt12</imdbid><uniqueid type="tmdb">abc</uniqueid></movie>');

        $this->assertSame([null, null, null], [$info->year, $info->tmdbId, $info->imdbId]);

        $episode = $this->parse('<episodedetails><season>1</season><episode>99999999</episode></episodedetails>');
        $this->assertEquals([new NfoEpisode(1, null)], $episode->episodes);
    }

    private function parse(string $content): NfoInfo
    {
        return (new NfoParser())->parse($content);
    }
}
