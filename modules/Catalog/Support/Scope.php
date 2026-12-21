<?php

declare(strict_types=1);

namespace Modules\Catalog\Support;

use Modules\Library\Services\AgeLimit;

/**
 * What an account may browse, as one list of integers that travels through the catalog beside
 * the plain library ids it replaces: a positive number is a whole library, a negative number is
 * one movie or show (the title id with its sign flipped) that a grant gives by itself, also when
 * it is part of a collection. At most one entry far below every title id carries the account's
 * age limit (PRO-05), which then holds for all the others. Nothing else needs to know the
 * difference; only the SQL does.
 */
final class Scope
{
    /**
     * Entries from here up to LIMIT_BASE + 37 are an age limit: twice the age, plus one when
     * titles without a rating are allowed. A title id would have to be about 9.2 quintillion
     * to come this low.
     */
    private const LIMIT_BASE = PHP_INT_MIN;

    private const LIMIT_TOP = PHP_INT_MIN + 37;

    /** The scope entry for a single movie or show. */
    public static function title(int $topId): int
    {
        return -$topId;
    }

    /** The scope entry that carries an age limit. */
    public static function ageLimit(AgeLimit $limit): int
    {
        return self::LIMIT_BASE + max(0, min(18, $limit->maxAge)) * 2 + ($limit->unrated ? 1 : 0);
    }

    /** @param list<int> $scope */
    public static function limitOf(array $scope): ?AgeLimit
    {
        foreach ($scope as $id) {
            if ($id <= self::LIMIT_TOP) {
                $value = $id - self::LIMIT_BASE;

                return new AgeLimit(intdiv($value, 2), $value % 2 === 1);
            }
        }

        return null;
    }

    /** @param list<int> $scope */
    public static function hasLibrary(array $scope, int $libraryId): bool
    {
        return in_array($libraryId, $scope, true);
    }

    /** @param list<int> $scope */
    public static function hasTitle(array $scope, int $topId): bool
    {
        return in_array(-$topId, $scope, true);
    }

    /**
     * @param list<int> $scope
     *
     * @return list<int>
     */
    public static function libraries(array $scope): array
    {
        return array_values(array_filter($scope, static fn (int $id): bool => $id > 0));
    }

    /**
     * @param list<int> $scope
     *
     * @return list<int>
     */
    public static function titles(array $scope): array
    {
        return array_values(array_map(
            static fn (int $id): int => -$id,
            array_filter($scope, static fn (int $id): bool => $id < 0 && $id > self::LIMIT_TOP),
        ));
    }

    /**
     * The condition "this movie or show is in scope" for a table alias of movies and shows (never
     * of seasons or episodes, which have the rating of their show); appends its binds.
     *
     * @param list<int>   $scope
     * @param list<mixed> $binds
     */
    public static function condition(string $alias, array $scope, array &$binds): string
    {
        // An empty list would be an empty IN (): 0 is never an id.
        $binds[] = self::libraries($scope) ?: [0];
        $binds[] = self::titles($scope) ?: [0];
        $limit   = self::limitOf($scope);

        if ($limit === null) {
            return "({$alias}.library_id IN ? OR {$alias}.id IN ?)";
        }

        $binds[] = $limit->maxAge;
        $binds[] = $limit->unrated ? 1 : 0;

        return "(({$alias}.library_id IN ? OR {$alias}.id IN ?) AND ({$alias}.rating_age <= ? OR ({$alias}.rating_age IS NULL AND ? = 1)))";
    }
}
