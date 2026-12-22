<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Modules\Library\Nfo\NfoEpisode;
use Modules\Library\Nfo\NfoInfo;
use Modules\Library\Nfo\NfoKind;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Recognition\ParseIssue;
use Modules\Library\Services\RecognizedFile;

/**
 * What the NFO files next to a video add to its name (REC-08). Whoever wrote an NFO
 * has said what the file is, so its title and year replace the guess from the file
 * name, and an episode NFO's season and episode numbers replace those read from it.
 * Pure. Files a person decided about never get here: they are not pending.
 *
 * A movie or show NFO without any record number whose title reads like a release name
 * ("Show S01 720p NF WEB-DL") is not used: media managers write such a file for a folder
 * they could not identify, and the file name says more than it.
 */
final class NfoRecognition
{
    /** An episode code ("S01E07"): a release name on its own. */
    private const EPISODE_CODE = '/(?<![\p{L}\p{N}])s\d{1,2}[ ._-]*e\d{1,3}(?![\p{L}\p{N}])/iu';

    /** Tags of a release; two of them make a title a release name. */
    private const RELEASE_TAG = '/(?<![\p{L}\p{N}])(?:s\d{1,2}|\d{3,4}p|web[ ._-]?(?:dl|rip)|blu[ ._-]?ray|b[dr][ ._-]?rip|hdtv|dvd[ ._-]?rip|remux|[xh][ ._-]?26[45]|hevc|ddp?\d?|aac\d?|ac3|dts|nf|amzn|dsnp|hmax)(?![\p{L}\p{N}])/iu';

    /** The name as linking is to use it. */
    public function parsed(RecognizedFile $file): ParsedName
    {
        $parsed  = $file->parsed;
        $movie   = $this->movieNfo($file);
        $episode = $this->episodeNfo($file);
        $show    = $this->showNfo($file);
        $numbers = $episode === null ? null : $this->numbers($episode);
        $kind    = $parsed->kind;

        // A name GuessIt could not read is known by its NFO, when that says enough.
        if ($kind === ParsedKind::Unrecognized) {
            $kind = match (true) {
                $numbers !== null && $show?->title !== null => ParsedKind::Episode,
                $movie?->title !== null                     => ParsedKind::Movie,
                default                                     => ParsedKind::Unrecognized,
            };
        }

        if ($kind === ParsedKind::Movie && $movie !== null) {
            return $this->with($parsed, $kind, title: $movie->title ?? $parsed->title, year: $movie->year ?? $parsed->year);
        }

        if ($kind !== ParsedKind::Episode || ($show === null && $numbers === null)) {
            return $parsed;
        }

        $title = $show->title ?? $parsed->title;
        $year  = $show->year ?? $parsed->year;

        if ($numbers === null) {
            return $this->with($parsed, $kind, title: $title, year: $year);
        }

        [$season, $episodes] = $numbers;
        $named                = count($episodes) === 1 ? ($episode->episodes[0] ?? null)?->title : null;

        return $this->with(
            $parsed,
            $kind,
            title: $title,
            year: $year,
            season: $season,
            episodes: $episodes,
            episodeTitle: $named ?? (count($episodes) === 1 && $parsed->episodes === $episodes ? $parsed->episodeTitle : null),
            // The numbers are no longer an assumption.
            issues: array_values(array_filter(
                $parsed->issues,
                static fn (ParseIssue $i): bool => ! in_array($i, [ParseIssue::SeasonAssumed, ParseIssue::AmbiguousSeason, ParseIssue::MissingEpisode, ParseIssue::DateBased, ParseIssue::MissingTitle], true),
            )),
        );
    }

    /** The plot of the movie or show a file belongs to, from its NFO, shown until TMDB says more. */
    public function plot(RecognizedFile $file, ParsedKind $kind): ?string
    {
        return $kind === ParsedKind::Movie ? $this->movieNfo($file)?->plot : $this->showNfo($file)?->plot;
    }

    /**
     * The content rating of the movie or show a file belongs to, from its NFO, and its minimum age.
     *
     * @return array{label: string, age: int|null}|null
     */
    public function rating(RecognizedFile $file, ParsedKind $kind): ?array
    {
        return AgeRatings::written($kind === ParsedKind::Movie ? $this->movieNfo($file)?->rating : $this->showNfo($file)?->rating);
    }

    private function movieNfo(RecognizedFile $file): ?NfoInfo
    {
        $info = $file->nfo?->info;

        return $info !== null && in_array($info->kind, [NfoKind::Movie, NfoKind::Link], true) && $this->describes($info) ? $info : null;
    }

    private function episodeNfo(RecognizedFile $file): ?NfoInfo
    {
        $info = $file->nfo?->info;

        return $info?->kind === NfoKind::Episode ? $info : null;
    }

    private function showNfo(RecognizedFile $file): ?NfoInfo
    {
        $info = $file->showNfo?->info;

        return $info !== null && in_array($info->kind, [NfoKind::Show, NfoKind::Link], true) && $this->describes($info) ? $info : null;
    }

    /** Whether an NFO identifies its title: by a record number, or by a title that is not a release name. */
    private function describes(NfoInfo $info): bool
    {
        if ($info->hasIds() || $info->title === null) {
            return true;
        }

        return preg_match(self::EPISODE_CODE, $info->title) !== 1
            && preg_match_all(self::RELEASE_TAG, $info->title) < 2;
    }

    /**
     * @return array{int, non-empty-list<int>}|null the season and episodes, when every
     *                                              <episodedetails> names both, in one season
     */
    private function numbers(NfoInfo $info): ?array
    {
        $seasons = array_unique(array_map(static fn (NfoEpisode $e): ?int => $e->season, $info->episodes));
        $numbers = array_map(static fn (NfoEpisode $e): ?int => $e->episode, $info->episodes);

        if ($info->episodes === [] || count($seasons) !== 1 || in_array(null, $seasons, true) || in_array(null, $numbers, true)) {
            return null;
        }

        $numbers = array_values(array_unique(array_map('intval', $numbers)));
        sort($numbers);

        return [(int) $seasons[array_key_first($seasons)], $numbers];
    }

    /**
     * @param list<int>|null        $episodes
     * @param list<ParseIssue>|null $issues
     */
    private function with(
        ParsedName $parsed,
        ParsedKind $kind,
        ?string $title,
        ?int $year,
        ?int $season = null,
        ?array $episodes = null,
        ?string $episodeTitle = null,
        ?array $issues = null,
    ): ParsedName {
        $numbered = $episodes !== null;

        return new ParsedName(
            $kind,
            $title,
            $parsed->alternativeTitle,
            $year,
            $numbered ? $season : $parsed->season,
            $numbered ? $episodes : $parsed->episodes,
            $numbered ? $episodeTitle : $parsed->episodeTitle,
            $parsed->part,
            $parsed->edition,
            $parsed->screenSize,
            $issues ?? ($title !== null ? array_values(array_filter($parsed->issues, static fn (ParseIssue $i): bool => $i !== ParseIssue::MissingTitle)) : $parsed->issues),
            $parsed->raw,
        );
    }
}
