<?php

declare(strict_types=1);

namespace Modules\Discovery\Services\Rules;

use InvalidArgumentException;
use Modules\Discovery\Config\Discovery;

/**
 * Weighs what a profile did and turns its signals into a taste (§8, Signals and Taste).
 * No database: the caller hands in what is known.
 */
final class TasteBuilder
{
    public function __construct(private readonly Discovery $config)
    {
    }

    /**
     * @param string $what            "like", "dislike", "movie" (watched) or "show" (episodes watched)
     * @param int    $days            since the last viewing or the mark
     * @param int    $playCount       of a movie
     * @param int    $watchedEpisodes of a show
     */
    public function signalWeight(string $what, int $days, int $playCount = 1, int $watchedEpisodes = 0): float
    {
        $weight = match ($what) {
            'like'    => $this->config->like,
            'dislike' => $this->config->dislike,
            'movie'   => $playCount >= 2 ? $this->config->watchedAgain : $this->config->watchedOnce,
            'show'    => $this->config->watchedOnce * min(1.0, $watchedEpisodes / max(1, $this->config->showEpisodesFull)),
            default   => throw new InvalidArgumentException('Unknown signal.'),
        };

        return $weight * 0.5 ** (max(0, $days) / max(1, $this->config->halfLifeDays));
    }

    /** How much a person's part in a title counts. */
    public function creditWeight(PersonCredit $credit): float
    {
        return match ($credit->role) {
            'director' => $this->config->director,
            'writer'   => $this->config->writer,
            default    => $this->actorWeight($credit),
        };
    }

    /**
     * @param list<Signal>       $signals
     * @param array<int, string> $personMarks  "like" or "dislike" by TMDB person id
     * @param int                $pool         how many candidates there are (N)
     * @param array<int, int>    $genreCounts  how many candidates have each genre (n_g)
     */
    public function build(array $signals, array $personMarks, int $pool, array $genreCounts): Taste
    {
        $people = [];
        $genres = [];
        $idf    = [];

        foreach ($genreCounts as $genre => $count) {
            $idf[$genre] = $this->idf($pool, $count);
        }

        foreach ($signals as $signal) {
            foreach ($signal->credits as $credit) {
                $people[$credit->tmdbId] = ($people[$credit->tmdbId] ?? 0.0) + $signal->weight * $this->creditWeight($credit);
            }

            foreach (array_unique($signal->genreIds) as $genre) {
                $idf[$genre] ??= $this->idf($pool, 0);
                $genres[$genre] = ($genres[$genre] ?? 0.0) + $signal->weight * $idf[$genre];
            }
        }

        foreach ($personMarks as $person => $mark) {
            $people[$person] = ($people[$person] ?? 0.0) + ($mark === 'like' ? 1 : -1) * $this->config->personMark;
        }

        $positive = array_filter($people, static fn (float $affinity): bool => $affinity > 0);
        uksort($positive, static fn (int $a, int $b): int => [$positive[$b], $a] <=> [$positive[$a], $b]);

        return new Taste($people, $genres, $idf, array_slice(array_keys($positive), 0, $this->config->topPeople));
    }

    private function idf(int $pool, int $count): float
    {
        return log(1 + max(1, $pool) / max(1, $count));
    }

    private function actorWeight(PersonCredit $credit): float
    {
        if ($credit->order !== null) {
            foreach ($this->config->billing as [$upTo, $weight]) {
                if ($credit->order + 1 <= $upTo) {
                    return $weight;
                }
            }

            return 0.0;
        }

        if ($credit->episodes !== null) {
            foreach ($this->config->episodes as [$atLeast, $weight]) {
                if ($credit->episodes >= $atLeast) {
                    return $weight;
                }
            }
        }

        // Nothing says how large the part was: as a small one.
        return (float) ($this->config->billing[array_key_last($this->config->billing)][1] ?? 0.0);
    }
}
