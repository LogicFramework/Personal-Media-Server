<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Matching;

use Modules\Metadata\Data\SearchResult;
use Normalizer;

/**
 * Scores search results against a recognized title and year, and decides whether
 * the best one is certain enough to apply. In doubt it asks for review (REC-05).
 *
 * Popularity only orders equal scores; it never raises confidence.
 */
class MatchScorer
{
    /** Required title similarity, whatever the year says. */
    private const MIN_TITLE_SIMILARITY = 0.9;

    public function __construct(
        private readonly float $autoMatchScore,
        private readonly float $autoMatchMargin,
    ) {
    }

    /**
     * @param list<SearchResult> $results
     */
    public function evaluate(MatchQuery $query, array $results): MatchResult
    {
        $candidates = [];

        foreach ($results as $result) {
            if ($result->kind !== $query->kind) {
                continue;
            }

            $similarity   = $this->titleSimilarity($query->title, $result);
            $candidates[] = new ScoredCandidate($result, $this->score($similarity, $query->year, $result->year), $similarity);
        }

        if ($candidates === []) {
            return new MatchResult(MatchStatus::NoCandidates, []);
        }

        usort(
            $candidates,
            static fn (ScoredCandidate $a, ScoredCandidate $b): int => [$b->score, $b->result->popularity] <=> [$a->score, $a->result->popularity],
        );

        $reason = $this->doubt($query, $candidates);

        return new MatchResult(
            $reason === null ? MatchStatus::Matched : MatchStatus::NeedsReview,
            $candidates,
            $reason,
        );
    }

    /**
     * Why the best candidate may not be applied, or null when nothing speaks against it.
     *
     * @param non-empty-list<ScoredCandidate> $candidates
     */
    private function doubt(MatchQuery $query, array $candidates): ?ReviewReason
    {
        $best = $candidates[0];
        $next = $candidates[1] ?? null;
        $year = $best->result->year;

        return match (true) {
            $best->titleSimilarity < self::MIN_TITLE_SIMILARITY                      => ReviewReason::TitleMismatch,
            $query->year !== null && $year !== null && abs($query->year - $year) > 1 => ReviewReason::YearMismatch,
            $best->score < $this->autoMatchScore                                     => ReviewReason::LowScore,
            $next !== null && round($best->score - $next->score, 4) < $this->autoMatchMargin => ReviewReason::Ambiguous,
            default                                                                  => null,
        };
    }

    /**
     * With a year: 80 % title, 20 % year; one year off counts half, because
     * release dates differ by country. Without one, even an exact title scores
     * only 0.9.
     */
    private function score(float $similarity, ?int $wanted, ?int $found): float
    {
        if ($wanted === null) {
            return round($similarity * 0.9, 4);
        }

        $year = match (true) {
            $found === null             => 0.0,
            $found === $wanted          => 1.0,
            abs($found - $wanted) === 1 => 0.5,
            default                     => 0.0,
        };

        return round($similarity * 0.8 + $year * 0.2, 4);
    }

    /**
     * Best similarity (0 to 1) to the localized name, the original one or, when they were
     * asked for, any other name the record is known by.
     */
    private function titleSimilarity(string $title, SearchResult $result): float
    {
        $wanted = $this->normalize($title);
        $best   = 0.0;

        foreach ([$result->name, $result->originalName, ...$result->otherNames] as $name) {
            if ($name !== null) {
                $best = max($best, $this->similarity($wanted, $this->normalize($name)));
            }
        }

        return round($best, 4);
    }

    private function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }

        if ($a === $b) {
            return 1.0;
        }

        $x          = mb_str_split($a);
        $y          = mb_str_split($b);
        $similarity = 1 - $this->distance($x, $y) / max(count($x), count($y));

        // "Part 2" and "Part 3" differ by one character but are different works.
        if ($this->numbers($a) !== $this->numbers($b)) {
            return min($similarity, 0.5);
        }

        // A missing leading article is a small difference.
        if ($this->withoutArticle($a) === $this->withoutArticle($b)) {
            return max($similarity, 0.95);
        }

        return $similarity;
    }

    /**
     * Levenshtein distance over characters; levenshtein() counts bytes.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    private function distance(array $a, array $b): int
    {
        $previous = range(0, count($b));

        foreach ($a as $i => $char) {
            $current = [$i + 1];

            foreach ($b as $j => $other) {
                $current[] = min(
                    $current[$j] + 1,
                    $previous[$j + 1] + 1,
                    $previous[$j] + ($char === $other ? 0 : 1),
                );
            }

            $previous = $current;
        }

        return $previous[count($b)];
    }

    /**
     * Lower case, without punctuation and without accents on Latin, Greek and
     * Cyrillic letters (marks carry meaning in other scripts); "&" reads as "and".
     */
    private function normalize(string $title): string
    {
        $title = Normalizer::normalize($title, Normalizer::FORM_KD) ?: $title;
        $title = (string) preg_replace('/(?<=[\p{Latin}\p{Greek}\p{Cyrillic}])\p{Mn}+/u', '', $title);
        $title = str_replace('&', ' and ', mb_strtolower($title));
        $title = (string) preg_replace('/[\'’]/u', '', $title);

        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $title));
    }

    /**
     * Numbers and the Roman numerals used for sequels. A lone "i" or "x" is
     * usually a word or letter, and "v" counts only after another word.
     *
     * @return list<string>
     */
    private function numbers(string $title): array
    {
        preg_match_all('/\p{N}+|\b(?:ii|iii|iv|vi|vii|viii|ix)\b|(?<= )v\b/u', $title, $matches);

        return $matches[0];
    }

    private function withoutArticle(string $title): string
    {
        return (string) preg_replace('/^(?:the|a|an) /', '', $title);
    }
}
