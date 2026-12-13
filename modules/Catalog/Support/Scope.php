<?php

declare(strict_types=1);

namespace Modules\Catalog\Support;

/**
 * What an account may browse, as one list of integers that travels through the catalog beside
 * the plain library ids it replaces: a positive number is a whole library, a negative number is
 * one movie or show (the title id with its sign flipped) that a grant gives by itself, also when
 * it is part of a collection. Nothing else needs to know the difference; only the SQL does.
 */
final class Scope
{
    /** The scope entry for a single movie or show. */
    public static function title(int $topId): int
    {
        return -$topId;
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
        return array_values(array_map(static fn (int $id): int => -$id, array_filter($scope, static fn (int $id): bool => $id < 0)));
    }

    /**
     * The condition "this movie or show is in scope" for a table alias; appends its binds.
     *
     * @param list<int>   $scope
     * @param list<mixed> $binds
     */
    public static function condition(string $alias, array $scope, array &$binds): string
    {
        // An empty list would be an empty IN (): 0 is never an id.
        $binds[] = self::libraries($scope) ?: [0];
        $binds[] = self::titles($scope) ?: [0];

        return "({$alias}.library_id IN ? OR {$alias}.id IN ?)";
    }
}
