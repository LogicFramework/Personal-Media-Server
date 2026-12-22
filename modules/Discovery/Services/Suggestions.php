<?php

declare(strict_types=1);

namespace Modules\Discovery\Services;

use Modules\Activity\Services\TasteMarks;
use Modules\Discovery\Repositories\SuggestionRepository;
use Modules\Discovery\Services\Rules\ReasonKind;
use Modules\Library\Services\Actor;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Services\CandidateFacts;

/**
 * A profile's suggestions as the last build left them, with what changed since applied when they
 * are read: a title marked, wanted or now on the server is gone at once, and one whose record
 * expired or that the account's age limit does not allow is not shown.
 */
class Suggestions
{
    public const PER_PAGE = 40;

    /** Titles in the Home row. */
    public const ROW = 20;

    /** Titles of the Home row that may share the same first reason. */
    private const SAME_REASON = 2;

    public function __construct(
        private readonly SuggestionRepository $store,
        private readonly TasteMarks $marks,
        private readonly OnServer $onServer,
        private readonly CandidateFacts $candidates,
        private readonly AgeGate $ages,
    ) {
    }

    /**
     * @param string|null $kind "movie", "show" or null for both
     *
     * @return array{items: list<array{kind: string, tmdbId: int, record: CandidateRecord, score: float, parts: array<string, float>, first: ReasonKind, reasons: array{signals: list<string>, people: list<int>, genres: list<int>, collection: int|null}}>, total: int}
     */
    public function page(Actor $actor, int $profileId, ?string $kind, int $page): array
    {
        $items = $this->current($actor, $profileId, $kind);

        return ['items' => array_slice($items, (max(1, $page) - 1) * self::PER_PAGE, self::PER_PAGE), 'total' => count($items)];
    }

    /**
     * The Home row: the best suggestions, at most two led by the same reason.
     *
     * @return list<array{kind: string, tmdbId: int, record: CandidateRecord, score: float, parts: array<string, float>, first: ReasonKind, reasons: array{signals: list<string>, people: list<int>, genres: list<int>, collection: int|null}}>
     */
    public function row(Actor $actor, int $profileId): array
    {
        $row   = [];
        $count = [];

        foreach ($this->current($actor, $profileId, null) as $item) {
            $group = $item['first']->value . ':' . self::leading($item);

            if (($count[$group] ?? 0) >= self::SAME_REASON) {
                continue;
            }

            $count[$group] = ($count[$group] ?? 0) + 1;
            $row[]         = $item;

            if (count($row) >= self::ROW) {
                break;
            }
        }

        return $row;
    }

    /** Whether the profile is shown this title: in its suggestions, its wanted list or its marks, and within the age limit. */
    public function isShown(Actor $actor, int $profileId, string $kind, int $tmdbId): bool
    {
        $known = $this->store->has($profileId, $kind, $tmdbId)
            || $this->marks->titleMark($profileId, $kind, $tmdbId) !== null
            || in_array(['kind' => $kind, 'tmdbId' => $tmdbId], array_map(static fn (array $w): array => ['kind' => $w['kind'], 'tmdbId' => $w['tmdbId']], $this->marks->wanted($profileId)), true);

        return $known && $this->ages->allowed($actor, [$kind . ':' . $tmdbId]) !== [];
    }

    /** Whether a list, even an empty one, was built for the profile with the age limit the account has now. */
    public function hasList(Actor $actor, int $profileId): bool
    {
        return $this->store->built($profileId, AgeGate::key($this->ages->limitOf($actor)));
    }

    /**
     * @return list<array{kind: string, tmdbId: int, record: CandidateRecord, score: float, parts: array<string, float>, first: ReasonKind, reasons: array{signals: list<string>, people: list<int>, genres: list<int>, collection: int|null}}>
     */
    private function current(Actor $actor, int $profileId, ?string $kind): array
    {
        $rows    = $this->store->of($profileId, $kind);
        $keys    = array_map(static fn (array $row): string => $row['kind'] . ':' . $row['tmdb_id'], $rows);
        $skip    = array_flip([
            ...array_keys($this->marks->titleMarks($profileId)),
            ...array_map(static fn (array $w): string => $w['kind'] . ':' . $w['tmdbId'], $this->marks->wanted($profileId)),
            ...array_keys($this->onServer->titles($actor, $keys)),
        ]);
        $records = $this->candidates->records(array_map(SuggestionBuilder::split(...), $this->ages->allowed($actor, $keys)));
        $items   = [];

        foreach ($rows as $index => $row) {
            $key = $keys[$index];

            if (isset($skip[$key]) || ! isset($records[$key])) {
                continue;
            }

            $reasons = json_decode($row['reasons'], true);
            $parts   = json_decode($row['parts'], true);
            $items[] = [
                'kind'    => $row['kind'],
                'tmdbId'  => $row['tmdb_id'],
                'record'  => $records[$key],
                'score'   => $row['score'],
                'parts'   => is_array($parts) ? $parts : [],
                'first'   => ReasonKind::tryFrom($row['first_reason']) ?? ReasonKind::Rated,
                'reasons' => (is_array($reasons) ? $reasons : []) + ['signals' => [], 'people' => [], 'genres' => [], 'collection' => null],
            ];
        }

        return $items;
    }

    /** @param array{first: ReasonKind, reasons: array{signals: list<string>, people: list<int>, genres: list<int>, collection: int|null}} $item */
    private static function leading(array $item): string
    {
        return (string) match ($item['first']) {
            ReasonKind::Collection => $item['reasons']['collection'],
            ReasonKind::Similar    => $item['reasons']['signals'][0] ?? '',
            ReasonKind::People     => $item['reasons']['people'][0] ?? '',
            ReasonKind::Genres     => $item['reasons']['genres'][0] ?? '',
            ReasonKind::Rated      => '',
        };
    }
}
