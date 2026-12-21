<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use CodeIgniter\Events\Events;
use Modules\Catalog\Events\TitlesLinked;
use Modules\Catalog\Jobs\LinkRequest;
use Modules\Catalog\Repositories\TitleMetadataRepository;
use Modules\Catalog\Repositories\TitleRepository;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\FileDetail;
use Modules\Library\Services\FileMatching;
use Modules\Library\Services\MatchState;

/**
 * What a person puts right (REC-06). Scans and metadata lookups leave all of it
 * alone afterwards (REC-07): files decided here are "manual" or "ignored",
 * which linking never looks at; a chosen record locks the match; typed fields
 * are locked. It trusts its caller: only administrators may reach it.
 */
class CatalogCorrection
{
    private const MAX_NAME = 500;

    private const MAX_OVERVIEW = 4000;

    private const MAX_NUMBER = 100_000;

    private const MAX_PART = 999;

    /** Most episodes one file is said to hold. */
    private const MAX_EPISODES = 20;

    private const MAX_RECORD = 2_147_483_647;

    public function __construct(
        private readonly TitleRepository $titles,
        private readonly TitleMetadataRepository $metadata,
        private readonly FileMatching $files,
    ) {
    }

    /**
     * @return Title a movie or show
     */
    public function title(int $titleId): Title
    {
        $title = $this->titles->find($titleId);

        return $title !== null && $title->libraryId !== null ? $title : throw new CorrectionException('unknownTitle');
    }

    public function file(int $fileId): FileDetail
    {
        return $this->files->file($fileId) ?? throw new CorrectionException('unknownFile');
    }

    /**
     * @return list<array{title: Title, show: Title|null}> what a file plays
     */
    public function playedBy(int $fileId): array
    {
        $played = [];

        foreach ($this->titles->titlesOfFile($fileId) as $id) {
            $title = $this->titles->find($id);

            if ($title !== null) {
                $season   = $title->parentId === null ? null : $this->titles->find($title->parentId);
                $played[] = ['title' => $title, 'show' => $season?->parentId === null ? null : $this->titles->find($season->parentId)];
            }
        }

        return $played;
    }

    /**
     * Says which record a movie or show is. What was held about it is dropped;
     * the next lookup fetches the chosen one.
     *
     * @return list<int> ids of the titles whose metadata no longer applies
     *
     * @throws CorrectionException "taken" when another title of the library is the record
     */
    public function chooseRecord(int $titleId, int $tmdbId): array
    {
        if ($tmdbId < 1 || $tmdbId > self::MAX_RECORD) {
            throw new CorrectionException('record');
        }

        $ids = $this->inLibraryOf($titleId, function (Title $title) use ($tmdbId): array {
            $holder = $this->titles->ofRecord((int) $title->libraryId, $title->kind, $tmdbId, $title->id);

            if ($holder !== null) {
                if ($this->hasFiles($holder)) {
                    throw new CorrectionException('taken', $holder->id);
                }

                // Nothing plays it any more, so it gives the record up.
                $this->metadata->forget($holder->id);
                $this->titles->decideRecord($holder->id, null, false);
            }

            $this->keepFiles($title);
            $ids = $this->metadata->forget($title->id);
            $this->titles->decideRecord($title->id, $tmdbId, true);

            return $ids;
        });
        $this->announce($titleId);

        return $ids;
    }

    /**
     * Says that a movie or show is not to be looked up.
     *
     * @return list<int> ids of the titles whose metadata no longer applies
     */
    public function withoutRecord(int $titleId): array
    {
        return $this->inLibraryOf($titleId, function (Title $title): array {
            $this->keepFiles($title);
            $ids = $this->metadata->forget($title->id);
            $this->titles->decideRecord($title->id, null, true, MetadataState::None->value);

            return $ids;
        });
    }

    /**
     * Withdraws every correction of a title: its record, and what was typed.
     *
     * @return list<int> ids of the titles whose metadata no longer applies
     */
    public function automatic(int $titleId): array
    {
        $ids = $this->inLibraryOf($titleId, function (Title $title): array {
            $this->titles->unlockFields($title->id);
            $this->titles->decideRecord($title->id, null, false);

            return $this->metadata->forget($title->id);
        });
        $this->announce($titleId);

        return $ids;
    }

    /**
     * Keeps the name and description a person wrote. A field left as it was, or
     * given as null, is not written and not locked.
     */
    public function edit(int $titleId, ?string $name, ?string $overview): void
    {
        $name     = $name === null ? null : $this->text($name, self::MAX_NAME);
        $overview = $overview === null ? null : $this->text($overview, self::MAX_OVERVIEW);

        if ($name === '') {
            throw new CorrectionException('name');
        }

        $this->inLibraryOf($titleId, function (Title $title) use ($name, $overview): void {
            $values = $fields = [];

            if ($name !== null && $name !== $title->name) {
                $key    = TitleKey::of($name);
                $values = ['name' => $name, 'sort_name' => $key, 'search_name' => $key];
                $fields = ['name'];
            }

            if ($overview !== null && $overview !== $this->text((string) $title->overview, self::MAX_OVERVIEW)) {
                $values['overview'] = $overview === '' ? null : $overview;
                $fields[]           = 'overview';
            }

            if ($values !== []) {
                $this->titles->correct($title->id, $values, $fields);
            }
        });
    }

    /**
     * Sets the content rating of a movie or show by hand (PRO-05) and keeps it from automation
     * (REC-07): its label, shown on the pages, and its minimum age, which decides who sees it.
     * Without an age the label's is used; with neither the title is unrated on purpose.
     *
     * @param string|null $label as shown, such as "PG-13"; null or empty for none
     * @param int|null    $age   0 to 18; null to read it from the label
     *
     * @throws CorrectionException "rating" for an age out of range or a label of no known age
     */
    public function rate(int $titleId, ?string $label, ?int $age): void
    {
        $label = AgeRatings::label($label === null ? null : $this->text($label, AgeRatings::MAX_LABEL));

        if ($age !== null && ($age < 0 || $age > 18)) {
            throw new CorrectionException('rating');
        }

        $age ??= AgeRatings::guess($label);

        if ($label !== null && $age === null) {
            throw new CorrectionException('rating');
        }

        $this->inLibraryOf($titleId, function (Title $title) use ($label, $age): void {
            $this->titles->correct($title->id, ['content_rating' => $label, 'rating_age' => $age], ['content_rating']);
        });
    }

    /** Whether the content rating of a title was set by hand. */
    public function ratingLocked(int $titleId): bool
    {
        return in_array('content_rating', $this->titles->lockedFields($titleId), true);
    }

    /**
     * Gives the content rating back to the metadata source; what is stored stays until its next
     * lookup.
     */
    public function automaticRating(int $titleId): void
    {
        $this->inLibraryOf($titleId, function (Title $title): void {
            $this->titles->unlockField($title->id, 'content_rating');
        });
    }

    /**
     * Gives every file of one movie or show to another of the same library, for
     * two titles that are one.
     *
     * @return list<int> ids of the titles whose metadata no longer applies
     */
    public function merge(int $fromId, int $intoId): array
    {
        return $this->inLibraryOf($fromId, function (Title $from) use ($intoId): array {
            $into = $this->titles->find($intoId);

            if ($into === null || $into->id === $from->id || $into->libraryId !== $from->libraryId || $into->kind !== $from->kind) {
                throw new CorrectionException('merge');
            }

            if ($from->kind === TitleKind::Movie) {
                $this->hand($from->id, $into->id);
            } else {
                foreach ($this->titles->episodesWithFiles($from->id) as $episode) {
                    $season = (int) $episode->seasonNumber;
                    $name   = $episode->name;
                    $this->hand($episode->id, $this->titles->episode(
                        $this->titles->season($into->id, $season),
                        $season,
                        (int) $episode->episodeNumber,
                        $name,
                        $name === '' ? '' : TitleKey::of($name),
                    ));
                }
            }

            $ids = $this->metadata->forget($from->id);
            $this->titles->decideRecord($from->id, null, false);

            return $ids;
        });
    }

    /**
     * Says that a file is this movie.
     *
     * @return int the movie, found by name and year or created
     */
    public function assignMovie(int $fileId, string $name, ?int $year, int $part): int
    {
        $file = $this->fileOfKind($fileId, LibraryKind::Movies);
        $name = $this->text($name, self::MAX_NAME);
        $this->checkName($name, $year);

        if ($part < 1 || $part > self::MAX_PART) {
            throw new CorrectionException('part');
        }

        $movie = $this->locked(function () use ($file, $name, $year, $part): int {
            $movie   = $this->findOrCreate($file->libraryId, TitleKind::Movie, $name, $year);
            $earlier = $this->titles->titlesOfFile($file->id);
            $this->titles->linkFile($file->id, [$movie], $part, null);
            $this->files->decide($file->id, MatchState::Manual);
            Replacements::announce($this->titles, $earlier, [$movie]);

            return $movie;
        });
        $this->announce($movie);

        return $movie;
    }

    /**
     * Says that a file holds these episodes of a show.
     *
     * @param list<int> $episodes
     *
     * @return int the show, found by name and year or created
     */
    public function assignEpisodes(int $fileId, string $name, ?int $year, int $season, array $episodes): int
    {
        $file = $this->fileOfKind($fileId, LibraryKind::Shows);
        $name = $this->text($name, self::MAX_NAME);
        $this->checkName($name, $year);
        $episodes = array_values(array_unique($episodes));

        if (
            $season < 0 || $season > self::MAX_NUMBER || $episodes === [] || count($episodes) > self::MAX_EPISODES
            || min($episodes) < 0 || max($episodes) > self::MAX_NUMBER
        ) {
            throw new CorrectionException('numbers');
        }

        $show = $this->locked(function () use ($file, $name, $year, $season, $episodes): int {
            $show     = $this->findOrCreate($file->libraryId, TitleKind::Show, $name, $year);
            $seasonId = $this->titles->season($show, $season);
            $targets  = array_map(fn (int $number): int => $this->titles->episode($seasonId, $season, $number, '', ''), $episodes);
            $earlier  = $this->titles->titlesOfFile($file->id);
            $this->titles->linkFile($file->id, $targets, 1, null);
            $this->files->decide($file->id, MatchState::Manual);
            Replacements::announce($this->titles, $earlier, $targets);

            return $show;
        });
        $this->announce($show);

        return $show;
    }

    /** Takes a file out of the catalog and keeps it out. The file itself is not touched. */
    public function ignore(int $fileId): void
    {
        $file = $this->file($fileId);

        $this->locked(function () use ($file): void {
            $this->titles->unlinkFile($file->id);
            $this->files->decide($file->id, MatchState::Ignored);
        });
    }

    /** Hands a file back to automatic recognition. */
    public function recognizeAgain(int $fileId): void
    {
        $file = $this->file($fileId);

        $this->locked(function () use ($file): void {
            $this->titles->unlinkFile($file->id);
            $this->files->decide($file->id, MatchState::Pending);
        });
        LinkRequest::push($file->libraryId);
    }

    private function hand(int $fromId, int $toId): void
    {
        $files = array_column($this->titles->files([$fromId]), 'media_file_id');
        $this->titles->moveFiles($fromId, $toId);
        Replacements::announce($this->titles, [$fromId], [$toId]);

        // So that no later rename or scan takes them back.
        foreach ($files as $file) {
            $this->files->decide($file, MatchState::Manual);
        }
    }

    /**
     * A decision about a title is also one about its files: should one be
     * renamed or moved later, it stays where the person saw it.
     */
    private function keepFiles(Title $title): void
    {
        $ids = $title->kind === TitleKind::Movie
            ? [$title->id]
            : array_map(static fn (Title $episode): int => $episode->id, $this->titles->episodesWithFiles($title->id));

        foreach (array_unique(array_column($this->titles->files($ids), 'media_file_id')) as $file) {
            $this->files->decide($file, MatchState::Manual);
        }
    }

    private function hasFiles(Title $title): bool
    {
        return $title->kind === TitleKind::Movie
            ? $this->titles->countFiles($title->id) > 0
            : $this->titles->episodesWithFiles($title->id) !== [];
    }

    /** The movie or show meant by a typed name and year: by its file names first, then as shown. */
    private function findOrCreate(int $libraryId, TitleKind $kind, string $name, ?int $year): int
    {
        $key = TitleKey::of($name);

        foreach ([$this->titles->named($libraryId, $kind, $key), $this->titles->shownAs($libraryId, $kind, $key)] as $found) {
            foreach ($found as $title) {
                $released = $title->releaseDate === null ? null : (int) substr($title->releaseDate, 0, 4);

                if ($title->year === $year || ($year !== null && $released === $year) || ($year === null && count($found) === 1)) {
                    return $title->id;
                }
            }
        }

        return $this->titles->insert($libraryId, $kind, $key, $name, $year);
    }

    private function fileOfKind(int $fileId, LibraryKind $kind): FileDetail
    {
        $file = $this->file($fileId);

        return $file->libraryKind === $kind || $file->libraryKind === LibraryKind::Mixed ? $file : throw new CorrectionException('kind');
    }

    private function checkName(string $name, ?int $year): void
    {
        if ($name === '') {
            throw new CorrectionException('name');
        }

        if ($year !== null && ($year < 1870 || $year > 2200)) {
            throw new CorrectionException('year');
        }
    }

    private function text(string $text, int $limit): string
    {
        // Stored text holds no NUL bytes and no invalid UTF-8.
        $text = str_replace(["\0", "\r\n", "\r"], ['', "\n", "\n"], mb_scrub($text, 'UTF-8'));

        return mb_substr(trim($text), 0, $limit);
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function locked(callable $work): mixed
    {
        return $this->titles->transaction($work);
    }

    /**
     * @template T
     *
     * @param callable(Title): T $work
     *
     * @return T
     */
    private function inLibraryOf(int $titleId, callable $work): mixed
    {
        // Read inside the transaction, which is exclusive.
        return $this->locked(fn (): mixed => $work($this->title($titleId)));
    }

    /** Asks whoever looks things up to look. */
    private function announce(int $titleId): void
    {
        Events::trigger(TitlesLinked::EVENT, new TitlesLinked((int) $this->title($titleId)->libraryId));
    }
}
