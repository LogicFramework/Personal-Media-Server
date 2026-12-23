<?php

declare(strict_types=1);

namespace Modules\Discovery\Services;

use App\Support\Demo;
use InvalidArgumentException;
use Modules\Activity\Services\TasteMarks;
use Modules\Activity\Services\TitleMark;
use Modules\Discovery\Services\Rules\ReasonKind;
use Modules\Library\Services\Actor;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Services\Artwork\CandidatePosters;
use Modules\Metadata\Services\CandidateFacts;

/**
 * What the Discover, Wanted and Hidden pages show, and their buttons (§10). Everything is
 * limited to the profile: it marks only titles it was shown.
 */
class SuggestionPages
{
    /** The buttons, and what each stores. */
    public const ACTIONS = ['want', 'liked', 'disliked', 'hide', 'restore', 'unwant'];

    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly SuggestionRuns $runs,
        private readonly TasteMarks $marks,
        private readonly OnServer $onServer,
        private readonly CandidateFacts $candidates,
        private readonly CandidatePosters $posters,
        private readonly AgeGate $ages,
    ) {
    }

    /**
     * @param string|null $kind "movie", "show" or null for both
     *
     * @return array{state: string, sections: list<array{reason: string, heading: string, items: list<array<string, mixed>>}>, page: int, pages: int, total: int}
     *         `state`: "noTmdb", "preparing" (a build was just queued), "checking" (nothing yet whose
     *         age rating is known and allowed) or "ready"
     */
    public function discover(Actor $actor, int $profileId, ?string $kind, int $page): array
    {
        $empty = ['sections' => [], 'page' => 1, 'pages' => 1, 'total' => 0];

        // The public demo has no token and builds nothing: it shows what is stored.
        if (! Demo::on() && config(Metadata::class)->token() === '') {
            return ['state' => 'noTmdb'] + $empty;
        }

        if (! $this->suggestions->hasList($actor, $profileId)) {
            if (Demo::on()) {
                return ['state' => 'ready'] + $empty;
            }

            $this->runs->requestBuild($profileId);

            return ['state' => 'preparing'] + $empty;
        }

        $found    = $this->suggestions->page($actor, $profileId, $kind, $page);
        $items    = $this->present($actor, $profileId, $found['items']);
        $sections = [];

        foreach ($items as $item) {
            $key = $item['first'] === ReasonKind::Similar ? 'similar:' . ($item['reasons']['signals'][0] ?? '') : $item['first']->value;

            $sections[$key] ??= [
                'reason'  => $item['first']->value,
                'heading' => $item['first'] === ReasonKind::Similar
                    ? lang('Discovery.section.' . ($item['leadLiked'] ? 'similar' : 'watched'), [$item['lead'] ?? ''])
                    : lang('Discovery.section.' . $item['first']->value),
                'items'   => [],
            ];
            $sections[$key]['items'][] = $item;
        }

        return [
            'state'    => $found['total'] === 0 && $this->ages->limitOf($actor) !== null ? 'checking' : 'ready',
            'sections' => array_values($sections),
            'page'     => max(1, $page),
            'pages'    => max(1, (int) ceil($found['total'] / Suggestions::PER_PAGE)),
            'total'    => $found['total'],
        ];
    }

    /**
     * The best suggestions for the Home row.
     *
     * @return list<array<string, mixed>>
     */
    public function row(Actor $actor, int $profileId): array
    {
        if (! Demo::on() && config(Metadata::class)->token() === '') {
            return [];
        }

        // Home, like Discover, asks for a profile's first list.
        if (! $this->suggestions->hasList($actor, $profileId)) {
            $this->runs->requestBuild($profileId);

            return [];
        }

        return $this->present($actor, $profileId, $this->suggestions->row($actor, $profileId));
    }

    /**
     * @return list<array{kind: string, tmdbId: int, name: string, year: int|null, poster: string|null, tmdb: string, imdb: string|null}> newest first
     */
    public function wanted(Actor $actor, int $profileId): array
    {
        return $this->listed($this->allowed($actor, array_map(static fn (array $w): string => $w['kind'] . ':' . $w['tmdbId'], $this->marks->wanted($profileId))));
    }

    /**
     * What every member wants, for the administrator: how many want each, never who.
     *
     * @return list<array{kind: string, tmdbId: int, name: string, year: int|null, poster: string|null, tmdb: string, imdb: string|null, profiles: int}> the most wanted first
     */
    public function wantedByAll(): array
    {
        $wanted = $this->marks->wantedByAll();
        $found  = [];

        foreach ($this->listed(array_map(static fn (array $w): array => [$w['kind'], $w['tmdbId']], $wanted)) as $index => $item) {
            // No cover: those are served to the profiles that were shown the title.
            $found[] = ['poster' => null, 'profiles' => $wanted[$index]['profiles']] + $item;
        }

        return $found;
    }

    /**
     * Titles hidden or marked as seen from the suggestions: those the server does not have.
     *
     * @return list<array{kind: string, tmdbId: int, name: string, year: int|null, poster: string|null, tmdb: string, imdb: string|null, mark: string}>
     */
    public function hidden(Actor $actor, int $profileId): array
    {
        $marks = $this->marks->titleMarks($profileId);
        $here  = $this->onServer->titles($actor, array_keys($marks));
        $found = [];

        foreach ($this->listed($this->allowed($actor, array_keys(array_diff_key($marks, $here)))) as $item) {
            $found[] = $item + ['mark' => $marks[$item['kind'] . ':' . $item['tmdbId']]['mark']->value];
        }

        return $found;
    }

    /**
     * One of the buttons.
     *
     * @return array{name: string, undo: string|null} the title's name, and the action that takes it back
     *
     * @throws InvalidArgumentException for an unknown action, kind or a title the profile was not shown
     */
    public function mark(Actor $actor, int $profileId, string $kind, int $tmdbId, string $action): array
    {
        if (! in_array($action, self::ACTIONS, true) || ! in_array($kind, ['movie', 'show'], true) || ! $this->suggestions->isShown($actor, $profileId, $kind, $tmdbId)) {
            throw new InvalidArgumentException('Not a suggestion of this profile.');
        }

        match ($action) {
            'want'     => $this->marks->want($profileId, $kind, $tmdbId),
            'unwant'   => $this->marks->unwant($profileId, $kind, $tmdbId),
            'liked'    => $this->marks->markTitle($profileId, $kind, $tmdbId, TitleMark::Like),
            'disliked' => $this->marks->markTitle($profileId, $kind, $tmdbId, TitleMark::Dislike),
            'hide'     => $this->marks->markTitle($profileId, $kind, $tmdbId, TitleMark::Hidden),
            'restore'  => $this->marks->markTitle($profileId, $kind, $tmdbId, null),
        };

        $name = $this->candidates->records([[$kind, $tmdbId]])[$kind . ':' . $tmdbId]->name ?? '';
        $name = $name !== '' ? $name : lang('Discovery.unknownTitle', [$tmdbId]);

        return ['name' => $name, 'undo' => match ($action) {
            'want'                       => 'unwant',
            'liked', 'disliked', 'hide' => 'restore',
            default                      => null,
        }];
    }

    /**
     * The cover of a title the profile was shown, from the server's own cache.
     *
     * @return string|null the picture's bytes
     */
    public function cover(Actor $actor, int $profileId, string $kind, int $tmdbId, string $file): ?string
    {
        if (! CandidatePosters::isFile($file) || ! in_array($kind, ['movie', 'show'], true) || ! $this->suggestions->isShown($actor, $profileId, $kind, $tmdbId)) {
            return null;
        }

        $record = $this->candidates->records([[$kind, $tmdbId]])[$kind . ':' . $tmdbId] ?? null;

        return $record?->posterPath === '/' . $file ? $this->posters->bytes($file) : null;
    }

    /** The address of a cover, served by cover(). */
    public static function coverUrl(string $kind, int $tmdbId, ?string $posterPath): ?string
    {
        return $posterPath === null ? null : '/suggestions/cover/' . $kind . '/' . $tmdbId . '/' . ltrim($posterPath, '/');
    }

    public static function tmdbUrl(string $kind, int $tmdbId): string
    {
        return 'https://www.themoviedb.org/' . ($kind === 'show' ? 'tv' : 'movie') . '/' . $tmdbId;
    }

    /**
     * @param list<array{kind: string, tmdbId: int, record: CandidateRecord, score: float, parts: array<string, float>, first: ReasonKind, reasons: array{signals: list<string>, people: list<int>, genres: list<int>, collection: int|null}}> $items
     *
     * @return list<array<string, mixed>>
     */
    private function present(Actor $actor, int $profileId, array $items): array
    {
        $liked   = array_keys(array_filter($this->marks->titleMarks($profileId), static fn (array $m): bool => $m['mark'] === TitleMark::Like));
        $liked   = array_flip($liked);
        $signals = array_values(array_unique(array_merge(...array_map(static fn (array $i): array => $i['reasons']['signals'], $items))));
        $names   = array_map(static fn ($title): string => $title->name, $this->onServer->titles($actor, $signals));
        $names  += array_filter(array_map(static fn (CandidateRecord $r): string => $r->name, $this->candidates->records(array_map(SuggestionBuilder::split(...), array_diff($signals, array_keys($names))))), static fn (string $n): bool => $n !== '');
        $people  = $this->candidates->personNames(array_merge(...array_map(static fn (array $i): array => $i['reasons']['people'], $items)));
        $genres  = $this->candidates->genreNames(array_merge(...array_map(static fn (array $i): array => $i['record']->genreIds, $items)));
        $imdb    = $this->candidates->imdbIds(array_map(static fn (array $i): array => [$i['kind'], $i['tmdbId']], $items));
        $found   = [];

        foreach ($items as $item) {
            $record  = $item['record'];
            $byLike  = static fn (bool $was): array => array_values(array_filter(array_map(
                static fn (string $key): ?string => isset($liked[$key]) === $was ? ($names[$key] ?? null) : null,
                $item['reasons']['signals'],
            )));
            $loved   = $byLike(true);
            $seen    = $byLike(false);
            $lead    = $item['reasons']['signals'][0] ?? null;
            $with    = array_values(array_filter(array_map(static fn (int $id): ?string => $people[$id] ?? null, $item['reasons']['people'])));
            $because = array_values(array_filter(array_map(static fn (int $id): ?string => $genres[$id] ?? null, $item['reasons']['genres'])));
            $reasons = array_values(array_filter([
                $item['reasons']['collection'] !== null ? lang('Discovery.reason.collection') : null,
                $loved !== [] ? lang('Discovery.reason.similar', [implode(lang('Discovery.and'), $loved)]) : null,
                $seen !== [] ? lang('Discovery.reason.watched', [implode(lang('Discovery.and'), $seen)]) : null,
                $with !== [] ? lang('Discovery.reason.people', [implode(lang('Discovery.and'), $with)]) : null,
                $because !== [] ? lang('Discovery.reason.genres', [implode(', ', $because)]) : null,
            ]));

            $found[] = $item + [
                'key'     => $item['kind'] . ':' . $item['tmdbId'],
                'name'    => $record->name,
                'year'    => $record->releaseDate === null ? null : (int) substr($record->releaseDate, 0, 4),
                'genres'  => array_values(array_filter(array_map(static fn (int $id): ?string => $genres[$id] ?? null, $record->genreIds))),
                'poster'  => self::coverUrl($item['kind'], $item['tmdbId'], $record->posterPath),
                'tmdb'    => self::tmdbUrl($item['kind'], $item['tmdbId']),
                'imdb'    => isset($imdb[$item['kind'] . ':' . $item['tmdbId']]) ? 'https://www.imdb.com/title/' . $imdb[$item['kind'] . ':' . $item['tmdbId']] . '/' : null,
                'lead'    => $lead === null ? null : ($names[$lead] ?? null),
                'leadLiked' => $lead !== null && isset($liked[$lead]),
                'because' => $reasons === [] ? [lang('Discovery.reason.rated')] : $reasons,
            ];
        }

        return $found;
    }

    /**
     * @param list<string> $keys "movie:603"
     *
     * @return list<array{string, int}> kind and TMDB id of those the account's age limit allows
     */
    private function allowed(Actor $actor, array $keys): array
    {
        return array_map(SuggestionBuilder::split(...), $this->ages->allowed($actor, $keys));
    }

    /**
     * @param list<array{string, int}> $keys
     *
     * @return list<array{kind: string, tmdbId: int, name: string, year: int|null, poster: string|null, tmdb: string, imdb: string|null}>
     */
    private function listed(array $keys): array
    {
        $records = $this->candidates->records($keys);
        $imdb    = $this->candidates->imdbIds($keys);
        $found   = [];

        foreach ($keys as [$kind, $id]) {
            $record  = $records[$kind . ':' . $id] ?? null;
            $name    = $record->name ?? '';
            $found[] = [
                'kind'   => $kind,
                'tmdbId' => $id,
                'name'   => $name !== '' ? $name : lang('Discovery.unknownTitle', [$id]),
                'year'   => $record?->releaseDate === null ? null : (int) substr((string) $record->releaseDate, 0, 4),
                'poster' => self::coverUrl($kind, $id, $record?->posterPath),
                'tmdb'   => self::tmdbUrl($kind, $id),
                'imdb'   => isset($imdb[$kind . ':' . $id]) ? 'https://www.imdb.com/title/' . $imdb[$kind . ':' . $id] . '/' : null,
            ];
        }

        return $found;
    }
}
