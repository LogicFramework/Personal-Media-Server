<?php

declare(strict_types=1);

namespace Modules\Discovery\Services\Rules;

use Modules\Discovery\Config\Discovery;

/**
 * Scores candidates against a taste (§8, Score and Reasons):
 * score = S·0.35 + P·0.30 + G·0.20 + Q·0.15 + bonus, clamped to 0…1.
 */
final class Scorer
{
    public function __construct(private readonly Discovery $config)
    {
    }

    /**
     * @param list<Signal>         $signals
     * @param list<CandidateInput> $candidates
     * @param array<int, true>     $begunCollections TMDB collection ids the profile has a positive signal in
     *
     * @return list<Suggestion> the highest score first
     */
    public function score(Taste $taste, array $signals, array $candidates, array $begunCollections): array
    {
        if ($candidates === []) {
            return [];
        }

        $similar = $this->similarity($signals);
        $quiet   = array_flip(array_map(static fn (Signal $s): string => $s->key(), array_filter($signals, static fn (Signal $s): bool => ! $s->explains)));
        $top     = array_flip($taste->topPeople());
        $mean    = $this->meanRating($candidates);
        $norm    = $this->genreNorm($taste->genres);
        $builder = new TasteBuilder($this->config);
        $raw     = [];

        foreach ($candidates as $index => $candidate) {
            $sources = $similar[$candidate->key()] ?? [];
            $people  = [];

            foreach ($candidate->credits as $credit) {
                if (isset($top[$credit->tmdbId])) {
                    $people[$credit->tmdbId] = ($people[$credit->tmdbId] ?? 0.0) + ($taste->people[$credit->tmdbId] ?? 0.0) * $builder->creditWeight($credit);
                }
            }

            $raw[$index] = [
                'S'       => array_sum($sources),
                'P'       => array_sum($people),
                'sources' => array_diff_key($sources, $quiet),
                'people'  => $people,
            ];
        }

        $scaleS = $this->scale(array_column($raw, 'S'));
        $scaleP = $this->scale(array_column($raw, 'P'));
        $found  = [];

        foreach ($candidates as $index => $candidate) {
            $parts = [
                'S'     => $this->clamp($raw[$index]['S'] / $scaleS, -1.0, 1.0),
                'P'     => $this->clamp($raw[$index]['P'] / $scaleP, -1.0, 1.0),
                'G'     => $this->genreFit($taste, $norm, $candidate->genreIds),
                'Q'     => $this->quality($candidate, $mean),
                'bonus' => $candidate->collectionTmdbId !== null && isset($begunCollections[$candidate->collectionTmdbId]) ? $this->config->collectionBonus : 0.0,
            ];
            $weights = $this->config->weights;
            $score   = $this->clamp(
                $weights['S'] * $parts['S'] + $weights['P'] * $parts['P'] + $weights['G'] * $parts['G'] + $weights['Q'] * $parts['Q'] + $parts['bonus'],
                0.0,
                1.0,
            );
            $reasons = [
                'signals'    => $this->leading($raw[$index]['sources']),
                'people'     => $this->leading($raw[$index]['people']),
                'genres'     => $this->leadingGenres($taste, $candidate->genreIds),
                'collection' => $parts['bonus'] > 0 ? $candidate->collectionTmdbId : null,
            ];

            $found[] = new Suggestion($candidate->kind, $candidate->tmdbId, $score, $parts, $this->first($parts, $reasons, $score), $reasons);
        }

        usort($found, static fn (Suggestion $a, Suggestion $b): int => [$b->score, $a->kind, $a->tmdbId] <=> [$a->score, $b->kind, $b->tmdbId]);

        return $found;
    }

    /**
     * What each signal contributes to the similarity of the titles it recommends.
     *
     * @param list<Signal> $signals
     *
     * @return array<string, array<string, float>> by candidate key, then by signal key
     */
    private function similarity(array $signals): array
    {
        $found  = [];
        $length = max(1, $this->config->recommendationLength);

        foreach ($signals as $signal) {
            foreach (array_values(array_unique($signal->recommends)) as $position => $tmdbId) {
                $key                             = $signal->kind . ':' . $tmdbId;
                $found[$key][$signal->key()] = ($found[$key][$signal->key()] ?? 0.0) + $signal->weight * max(0.0, 1 - $position / $length);
            }
        }

        return $found;
    }

    /**
     * The percentile of the positive values that becomes 1; 1 when there are none.
     *
     * @param list<float> $values
     */
    private function scale(array $values): float
    {
        $positive = array_values(array_filter($values, static fn (float $value): bool => $value > 0));

        if ($positive === []) {
            return 1.0;
        }

        sort($positive);
        $rank = (int) ceil($this->config->normalizePercentile / 100 * count($positive)) - 1;

        return $positive[max(0, min(count($positive) - 1, $rank))];
    }

    /**
     * @param list<CandidateInput> $candidates
     */
    private function meanRating(array $candidates): float
    {
        $ratings = array_values(array_filter(array_map(static fn (CandidateInput $c): ?float => $c->rating, $candidates), static fn (?float $r): bool => $r !== null));

        return $ratings === [] ? $this->config->qualityFloor : array_sum($ratings) / count($ratings);
    }

    /** TMDB's rating, distrusting few votes: WR = v/(v+m)·R + m/(v+m)·C. */
    private function quality(CandidateInput $candidate, float $mean): float
    {
        $votes  = $candidate->rating === null ? 0 : max(0, (int) $candidate->votes);
        $m      = max(1, $this->config->voteWeight);
        $rating = (float) $candidate->rating;
        $wr     = ($votes / ($votes + $m)) * $rating + ($m / ($votes + $m)) * $mean;

        return $this->clamp(($wr - $this->config->qualityFloor) / max(0.001, $this->config->qualitySpan), 0.0, 1.0);
    }

    /** @param array<int, float> $genres */
    private function genreNorm(array $genres): float
    {
        return sqrt(array_sum(array_map(static fn (float $g): float => $g * $g, $genres)));
    }

    /**
     * The cosine between the profile's genres and the candidate's.
     *
     * @param list<int> $genreIds
     */
    private function genreFit(Taste $taste, float $norm, array $genreIds): float
    {
        $genreIds = array_values(array_unique($genreIds));

        if ($norm <= 0 || $genreIds === []) {
            return 0.0;
        }

        $dot  = 0.0;
        $self = 0.0;

        foreach ($genreIds as $genre) {
            $weight = $taste->idf($genre);
            $dot   += ($taste->genres[$genre] ?? 0.0) * $weight;
            $self  += $weight * $weight;
        }

        return $self <= 0 ? 0.0 : $this->clamp($dot / ($norm * sqrt($self)), -1.0, 1.0);
    }

    /**
     * Up to two keys whose positive contribution is highest.
     *
     * @template T of int|string
     *
     * @param array<T, float> $contributions
     *
     * @return list<T>
     */
    private function leading(array $contributions): array
    {
        $positive = array_filter($contributions, static fn (float $value): bool => $value > 0);
        uksort($positive, static fn (int|string $a, int|string $b): int => [$positive[$b], (string) $a] <=> [$positive[$a], (string) $b]);

        return array_slice(array_keys($positive), 0, 2);
    }

    /**
     * @param list<int> $genreIds
     *
     * @return list<int> up to two of the candidate's genres the profile likes most
     */
    private function leadingGenres(Taste $taste, array $genreIds): array
    {
        $liked = [];

        foreach (array_unique($genreIds) as $genre) {
            if (($taste->genres[$genre] ?? 0.0) > 0) {
                $liked[$genre] = $taste->genres[$genre];
            }
        }

        return $this->leading($liked);
    }

    /**
     * @param array{S: float, P: float, G: float, Q: float, bonus: float} $parts
     * @param array{signals: list<string>, people: list<int>, genres: list<int>, collection: int|null} $reasons
     */
    private function first(array $parts, array $reasons, float $score): ReasonKind
    {
        if ($reasons['collection'] !== null) {
            return ReasonKind::Collection;
        }

        $weights = $this->config->weights;
        $share   = $this->config->firstReasonShare * $score;

        foreach ([[ReasonKind::Similar, 'S', 'signals'], [ReasonKind::People, 'P', 'people'], [ReasonKind::Genres, 'G', 'genres']] as [$kind, $part, $reason]) {
            if ($score > 0 && $reasons[$reason] !== [] && $weights[$part] * $parts[$part] >= $share) {
                return $kind;
            }
        }

        return ReasonKind::Rated;
    }

    private function clamp(float $value, float $low, float $high): float
    {
        return max($low, min($high, $value));
    }
}
