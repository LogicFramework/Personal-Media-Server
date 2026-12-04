<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Recognition\GuessItResultMapper;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Recognition\ParseIssue;
use Modules\Library\Recognition\ParseRequest;

/**
 * @internal
 */
final class GuessItResultMapperTest extends CIUnitTestCase
{
    public function testSeasonOneIsAssumedAndFlagged(): void
    {
        $parsed = $this->show('Show/Show - E03.mkv', ['title' => 'Show', 'episode' => 3]);

        $this->assertSame(1, $parsed->season);
        $this->assertSame([ParseIssue::SeasonAssumed], $parsed->issues);
    }

    public function testSeasonZeroIsASpecial(): void
    {
        $parsed = $this->show('Show/Specials/E02.mkv', ['title' => 'Specials', 'episode' => 2]);

        $this->assertTrue($parsed->isSpecial());
        $this->assertSame('Show', $parsed->title);
        $this->assertSame([], $parsed->issues);
    }

    public function testEpisodesAreSortedAndUnique(): void
    {
        $parsed = $this->show('Show - S01E02E01.mkv', ['title' => 'Show', 'season' => 1, 'episode' => [2, 1, 2]]);

        $this->assertSame([1, 2], $parsed->episodes);
    }

    public function testSeasonFolderNameIsNeverTheShowTitle(): void
    {
        $parsed = $this->show('Season 1/S01E01.mkv', ['title' => 'Season', 'season' => 1, 'episode' => 1]);

        $this->assertSame(ParsedKind::Unrecognized, $parsed->kind);
        $this->assertSame([ParseIssue::MissingTitle], $parsed->issues);

        $named = $this->show('Season 1/Show - S01E01.mkv', ['title' => 'Show', 'season' => 1, 'episode' => 1]);
        $this->assertSame('Show', $named->title);
    }

    public function testShowFolderTagsAndSeparatorsAreCleaned(): void
    {
        $parsed = $this->show(
            'My.Show.(2020) [tvdbid-1]/Season 1/x.mkv',
            ['season' => 1, 'episode' => 1],
        );

        $this->assertSame(['My Show', 2020], [$parsed->title, $parsed->year]);
    }

    /**
     * @dataProvider provideUnusableResultIsNotGuessed
     *
     * @param array<string, mixed> $result
     */
    public function testUnusableResultIsNotGuessed(array $result, ParseIssue $issue): void
    {
        $parsed = $this->show('file.mkv', $result);

        $this->assertSame(ParsedKind::Unrecognized, $parsed->kind);
        $this->assertSame([$issue], $parsed->issues);
        $this->assertSame($result, $parsed->raw);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ParseIssue}>
     */
    public static function provideUnusableResultIsNotGuessed(): iterable
    {
        yield 'no title' => [['season' => 1, 'episode' => 1], ParseIssue::MissingTitle];

        yield 'no episode' => [['title' => 'Show', 'season' => 1], ParseIssue::MissingEpisode];

        yield 'date' => [['title' => 'Show', 'date' => '2023-03-14'], ParseIssue::DateBased];

        yield 'two seasons' => [['title' => 'Show', 'season' => [1, 2], 'episode' => 1], ParseIssue::AmbiguousSeason];

        yield 'implausible range' => [['title' => 'Show', 'season' => 1, 'episode' => range(1, 40)], ParseIssue::TooManyEpisodes];
    }

    public function testMovieWithoutTitleIsUnrecognized(): void
    {
        $parsed = (new GuessItResultMapper())->map([], new ParseRequest('1080p.mkv', LibraryKind::Movies));

        $this->assertSame(ParsedKind::Unrecognized, $parsed->kind);
        $this->assertSame([ParseIssue::MissingTitle], $parsed->issues);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function show(string $path, array $result): ParsedName
    {
        return (new GuessItResultMapper())->map($result, new ParseRequest($path, LibraryKind::Shows));
    }
}
