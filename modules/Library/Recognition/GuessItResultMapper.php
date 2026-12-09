<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

/**
 * Turns a GuessIt result into a movie or episode, correcting it where the folder
 * structure and the library kind say more. Pure: no I/O.
 */
final class GuessItResultMapper
{
    /** A longer run is far more likely a misreading than one file. */
    private const MAX_EPISODES = 24;

    private const EPISODE_MARKER = '/(?<![\p{L}\p{N}])(?:s\d{1,2}[ ._-]*e\d|\d{1,2}x\d{2})/iu';

    /**
     * @param array<string, mixed> $result
     */
    public function map(array $result, ParseRequest $request): ParsedName
    {
        $name = $request->relativePath;
        $name = substr($name, (int) strrpos('/' . $name, '/'));
        $dot  = strrpos($name, '.');
        $stem = $dot === false ? $name : substr($name, 0, $dot);

        $episode = match ($request->libraryKind) {
            LibraryKind::Movies => false,
            LibraryKind::Shows  => true,
            LibraryKind::Mixed  => $this->looksLikeEpisode($result, $request->relativePath),
        };

        return $episode
            ? $this->episode($result, $request->relativePath, $stem)
            : $this->movie($result, $stem);
    }

    /**
     * Mixed libraries: a file is an episode when GuessIt reads it as one and finds
     * an episode number or a date, or when it sits in a season folder with a number.
     * Everything else is a movie.
     *
     * @param array<string, mixed> $result
     */
    private function looksLikeEpisode(array $result, string $path): bool
    {
        $numbered = $this->integers($result['episode'] ?? null) !== [] || isset($result['date']);

        if (($result['type'] ?? null) === 'episode' && $numbered) {
            return true;
        }

        return $numbered && FolderContext::fromPath($path)->season !== null;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function movie(array $result, string $stem): ParsedName
    {
        $year  = $this->integer($result['year'] ?? null);
        $title = $this->text($result['title'] ?? null);

        if ($title === null) {
            return new ParsedName(ParsedKind::Unrecognized, year: $year, issues: [ParseIssue::MissingTitle], raw: $result);
        }

        // The folder may carry the disc number ("Movie/CD1/file"), hence GuessIt as a fallback.
        $part  = PartMarker::number($stem, $year, ParsedKind::Movie)
            ?? $this->integer($result['cd'] ?? $result['disc'] ?? null);
        $words = $part === null ? PartMarker::titleWords($stem, $year) : null;

        if ($words !== null && mb_stripos($title, $words) === false) {
            $title .= ' ' . $words;
        }

        $alternative = $this->text($result['alternative_title'] ?? null);

        if ($alternative !== null && PartMarker::number($alternative, null, ParsedKind::Movie) !== null) {
            $alternative = null;
        }

        return new ParsedName(
            ParsedKind::Movie,
            title: $title,
            alternativeTitle: $alternative,
            year: $year,
            part: $part,
            edition: $this->joined($result['edition'] ?? null),
            screenSize: $this->text($result['screen_size'] ?? null),
            raw: $result,
        );
    }

    /**
     * @param array<string, mixed> $result
     */
    private function episode(array $result, string $path, string $stem): ParsedName
    {
        $folders = FolderContext::fromPath($path);

        // The show folder wins: it keeps all episodes of a show together, however the files are named.
        if ($folders->showTitle !== null) {
            $title = $folders->showTitle;
            $year  = $folders->showYear;
        } else {
            $title = $folders->season === null
                ? $this->titleOfPath($result, $stem)
                : $this->titleFromFileName($result, $stem);
            $year = $this->showYear($result, $path);
        }

        $episodes = $this->integers($result['episode'] ?? null);
        $seasons  = $this->integers($result['season'] ?? null);
        $issues   = [];

        if ($title === null) {
            $issues[] = ParseIssue::MissingTitle;
        }

        if (count($seasons) > 1) {
            $issues[] = ParseIssue::AmbiguousSeason;
        }

        if ($episodes === []) {
            $issues[] = isset($result['date']) ? ParseIssue::DateBased : ParseIssue::MissingEpisode;
        } elseif (count($episodes) > self::MAX_EPISODES) {
            $issues[] = ParseIssue::TooManyEpisodes;
        }

        if ($issues !== []) {
            return new ParsedName(ParsedKind::Unrecognized, title: $title, year: $year, issues: $issues, raw: $result);
        }

        // A season in the file name beats the folder it happens to be in.
        $season = $seasons[0] ?? $folders->season;

        if ($season === null) {
            $season   = 1;
            $issues[] = ParseIssue::SeasonAssumed;
        }

        $episodeTitle = $this->text($result['episode_title'] ?? null);

        // "S01E12 & E13" leaves the ampersand behind as an episode title.
        if ($episodeTitle !== null && preg_match('/[\p{L}\p{N}]/u', $episodeTitle) !== 1) {
            $episodeTitle = null;
        }

        return new ParsedName(
            ParsedKind::Episode,
            title: $title,
            year: $year,
            season: $season,
            episodes: $episodes,
            episodeTitle: $episodeTitle,
            part: PartMarker::number($stem, null, ParsedKind::Episode),
            edition: $this->joined($result['edition'] ?? null),
            screenSize: $this->text($result['screen_size'] ?? null),
            issues: $issues,
            raw: $result,
        );
    }

    /**
     * The title when no season folder says which show this is. GuessIt reads the
     * whole path; with a folder named after the release it can take a tag in the
     * file name (the streaming service, say) for the title. When the path's title
     * is found inside the file name but is not how it begins, and the file name
     * begins with the title GuessIt reads from it alone, that one is the show. A
     * title that comes from a folder ("Show/Episode 05.mkv") stands.
     *
     * @param array<string, mixed> $result
     */
    private function titleOfPath(array $result, string $stem): ?string
    {
        $plain = static fn (string $value): string => mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value));
        $start = $plain($stem);
        $path  = $this->text($result['title'] ?? null);
        $file  = $this->text($result['file_title'] ?? null);

        if ($path === null || $file === null) {
            return $path ?? $file;
        }

        $inTheName   = str_contains($start, $plain($path)) && ! str_starts_with($start, $plain($path));
        $nameStartsW = str_starts_with($start, $plain($file));

        return $inTheName && $nameStartsW ? $file : $path;
    }

    /**
     * For a library folder that is the show itself ("Season 1/Show - S01E01"): only
     * a title found in the file name counts, never the name of the season folder.
     *
     * @param array<string, mixed> $result
     */
    private function titleFromFileName(array $result, string $stem): ?string
    {
        $title = $this->text($result['title'] ?? null);

        if ($title === null) {
            return null;
        }

        $plain = static fn (string $value): string => mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value));

        return str_starts_with($plain($stem), $plain($title)) ? $title : null;
    }

    /**
     * A number in an episode's name is not the year of the show: accept a year only
     * when it precedes the episode marker.
     *
     * @param array<string, mixed> $result
     */
    private function showYear(array $result, string $path): ?int
    {
        $year = $this->integer($result['year'] ?? null);

        if ($year === null) {
            return null;
        }

        $head = (preg_split(self::EPISODE_MARKER, $path, 2) ?: [$path])[0];

        return str_contains($head, (string) $year) ? $year : null;
    }

    private function text(mixed $value): ?string
    {
        $value = is_array($value) ? ($value[0] ?? null) : $value;

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function joined(mixed $value): ?string
    {
        $values = array_filter((array) $value, is_string(...));

        return $values === [] ? null : implode(', ', $values);
    }

    private function integer(mixed $value): ?int
    {
        return $this->integers($value)[0] ?? null;
    }

    /**
     * @return list<int> Ascending, without duplicates.
     */
    private function integers(mixed $value): array
    {
        $numbers = array_values(array_unique(array_filter(
            is_array($value) ? $value : [$value],
            static fn (mixed $n): bool => is_int($n) && $n >= 0,
        )));
        sort($numbers);

        return $numbers;
    }
}
