<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Closure;
use CodeIgniter\Events\Events;
use Modules\Catalog\Events\TitlesReplaced;
use Modules\Catalog\Repositories\TitleRepository;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Recognition\ParseIssue;
use Modules\Library\Services\FileMatching;
use Modules\Library\Services\MatchState;
use Modules\Library\Services\RecognizedFile;

/**
 * Creates movies, shows, seasons and episodes from recognized file names and
 * links the files to them (REC-01 to REC-03).
 *
 * Only pending files are looked at, so the links of all others, among them those
 * a person made, survive every scan. Titles are never deleted here: one whose
 * files are gone is merely not shown, and takes its files back when they return
 * (LIB-05, LIB-06).
 */
class CatalogLinker
{
    private const BATCH = 200;

    /** Larger numbers are misread names, not seasons or episodes. */
    private const MAX_NUMBER = 100_000;

    private const MAX_PART = 999;

    private const MAX_NAME = 500;

    /** Confidence of a link made on an assumption; it stays listed for review. */
    private const ASSUMED_CONFIDENCE = 0.5;

    public function __construct(
        private readonly TitleRepository $titles,
        private readonly FileMatching $files,
    ) {
    }

    /**
     * Links every pending file of a library. Running it again changes nothing.
     *
     * @param Closure(): void|null $tick Called before each file; may throw to stop.
     *
     * @return int number of files taken off the pending list
     */
    public function linkLibrary(int $libraryId, ?Closure $tick = null): int
    {
        $after = $handled = 0;

        while (($batch = $this->files->pending($libraryId, $after, self::BATCH)) !== []) {
            foreach ($batch as $file) {
                if ($tick !== null) {
                    $tick();
                }

                $after = $file->id;
                $handled += $this->link($file) ? 1 : 0;
            }
        }

        return $handled;
    }

    private function link(RecognizedFile $file): bool
    {
        $parsed     = $file->parsed;
        $recognized = $this->isUsable($parsed);
        $assumed    = in_array(ParseIssue::SeasonAssumed, $parsed->issues, true);
        $state      = $recognized && ! $assumed ? MatchState::Matched : MatchState::Review;
        $confidence = match (true) {
            ! $recognized => null,
            $assumed      => self::ASSUMED_CONFIDENCE,
            default       => 1.0,
        };

        return $this->titles->transaction(function () use ($file, $recognized, $state, $confidence): bool {
            $this->titles->lockLibrary($file->libraryId);

            // First, so that a file which changed meanwhile creates nothing.
            if (! $this->files->resolve($file, $state, $confidence)) {
                return false;
            }

            // An unrecognized new name leaves earlier links as they were.
            if ($recognized) {
                $earlier = $this->titles->titlesOfFile($file->id);
                $targets = $file->parsed->kind === ParsedKind::Movie ? [$this->movie($file)] : $this->episodes($file);
                $part    = max(1, min(self::MAX_PART, $file->parsed->part ?? 1));

                $this->titles->linkFile($file->id, $targets, $part, $this->versionLabel($file->parsed));
                $this->announceReplaced($earlier, $targets);
            }

            return true;
        });
    }

    /**
     * Tells which titles took over from those this file was the last one of.
     * As many new as left titles pair up in viewing order; otherwise every new
     * title takes over from every left one.
     *
     * @param list<int>           $earlier
     * @param non-empty-list<int> $targets in viewing order
     */
    private function announceReplaced(array $earlier, array $targets): void
    {
        $added = array_values(array_diff($targets, $earlier));
        $left  = array_values(array_filter(
            array_diff($earlier, $targets),
            fn (int $id): bool => $this->titles->countFiles($id) === 0,
        ));

        if ($added === [] || $left === []) {
            return;
        }

        $order = [];

        foreach ($left as $id) {
            $title      = $this->titles->find($id);
            $order[$id] = [$title?->seasonNumber, $title?->episodeNumber, $id];
        }

        usort($left, static fn (int $a, int $b): int => $order[$a] <=> $order[$b]);
        $replacements = [];

        foreach ($left as $index => $id) {
            $replacements[$id] = count($left) === count($added) ? [$added[$index]] : $added;
        }

        Events::trigger(TitlesReplaced::EVENT, new TitlesReplaced($replacements));
    }

    private function isUsable(ParsedName $parsed): bool
    {
        return match ($parsed->kind) {
            ParsedKind::Unrecognized => false,
            ParsedKind::Movie        => $parsed->title !== null,
            ParsedKind::Episode      => $parsed->title !== null
                && $parsed->season !== null && $parsed->season <= self::MAX_NUMBER
                && $parsed->episodes !== [] && max($parsed->episodes) <= self::MAX_NUMBER,
        };
    }

    /** The movie of a file: found by name and year, or created. */
    private function movie(RecognizedFile $file): int
    {
        $name = $this->clipped((string) $file->parsed->title);
        $key  = TitleKey::of($name);
        $year = $file->parsed->year;

        foreach ($this->titles->named($file->libraryId, TitleKind::Movie, $key) as $movie) {
            if ($movie->year === $year) {
                return $movie->id;
            }
        }

        // A renamed file that is all there is to its movie renames the movie, so
        // that the title, and what profiles have attached to it, stays (LIB-07).
        $earlier = $this->titles->titlesOfFile($file->id);

        if (count($earlier) === 1) {
            $movie = $this->titles->find($earlier[0]);

            if ($movie?->kind === TitleKind::Movie && ! $movie->matchLocked && $this->titles->countFiles($movie->id) === 1) {
                $this->titles->rename($movie->id, $key, $name, $year);

                return $movie->id;
            }
        }

        return $this->titles->insert($file->libraryId, TitleKind::Movie, $key, $name, $year);
    }

    /**
     * @return non-empty-list<int> the episodes in a file, with their show and season created as needed
     */
    private function episodes(RecognizedFile $file): array
    {
        $parsed   = $file->parsed;
        $season   = (int) $parsed->season;
        $seasonId = $this->titles->season($this->show($file), $season);

        // One name cannot be told apart into several episodes.
        $name = count($parsed->episodes) === 1 && $parsed->episodeTitle !== null ? $this->clipped($parsed->episodeTitle) : '';
        $key  = $name === '' ? '' : TitleKey::of($name);

        return array_map(
            fn (int $number): int => $this->titles->episode($seasonId, $season, $number, $name, $key),
            $parsed->episodes,
        );
    }

    /**
     * The show of an episode. Not every file of a show carries its year: one
     * without joins the only show of that name, and the first year seen is
     * given to a show that had none.
     */
    private function show(RecognizedFile $file): int
    {
        $name  = $this->clipped((string) $file->parsed->title);
        $key   = TitleKey::of($name);
        $year  = $file->parsed->year;
        $shows = $this->titles->named($file->libraryId, TitleKind::Show, $key);
        $ids   = [];

        foreach ($shows as $show) {
            $ids[$show->year ?? 0] = $show->id;
        }

        if (isset($ids[$year ?? 0])) {
            return $ids[$year ?? 0];
        }

        if ($year === null && count($shows) === 1) {
            return $shows[0]->id;
        }

        if ($year !== null && isset($ids[0])) {
            $this->titles->setYear($ids[0], $year);

            return $ids[0];
        }

        return $this->titles->insert($file->libraryId, TitleKind::Show, $key, $name, $year);
    }

    private function versionLabel(ParsedName $parsed): ?string
    {
        $label = implode(' · ', array_filter([$parsed->edition, $parsed->screenSize]));

        return $label === '' ? null : $this->clipped($label);
    }

    private function clipped(string $text): string
    {
        return mb_substr(trim($text), 0, self::MAX_NAME);
    }
}
