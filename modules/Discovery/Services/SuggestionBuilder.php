<?php

declare(strict_types=1);

namespace Modules\Discovery\Services;

use CodeIgniter\I18n\Time;
use DateTimeImmutable;
use DateTimeZone;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Activity\Services\StateOverview;
use Modules\Activity\Services\TasteMarks;
use Modules\Activity\Services\TitleMark;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\CatalogCollections;
use Modules\Catalog\Services\MetadataState;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Discovery\Config\Discovery;
use Modules\Discovery\Repositories\SuggestionRepository;
use Modules\Discovery\Services\Rules\CandidateInput;
use Modules\Discovery\Services\Rules\PersonCredit;
use Modules\Discovery\Services\Rules\Scorer;
use Modules\Discovery\Services\Rules\Signal;
use Modules\Discovery\Services\Rules\Suggestion;
use Modules\Discovery\Services\Rules\TasteBuilder;
use Modules\Library\Services\Actor;
use Modules\Metadata\Services\CandidateFacts;
use Modules\Metadata\Services\TitleFacts;

/**
 * Builds a profile's suggestions from what it watched and marked, of titles the account does not
 * have on the server, with what is stored now (§8, §9). Asks TMDB nothing: it reports the lookups
 * that would make the next build better.
 */
class SuggestionBuilder
{
    /** Titles of the library read for a cold start. */
    private const COLD_START_TITLES = 500;

    public function __construct(
        private readonly Discovery $config,
        private readonly TasteMarks $marks,
        private readonly StateOverview $states,
        private readonly Catalog $catalog,
        private readonly CatalogBrowser $browser,
        private readonly CatalogCollections $collections,
        private readonly OnServer $onServer,
        private readonly TitleFacts $facts,
        private readonly CandidateFacts $candidates,
        private readonly SuggestionRepository $store,
        private readonly AgeGate $ages,
    ) {
    }

    public function build(Actor $actor, int $profileId): BuildResult
    {
        $now     = Time::now('UTC');
        $limit   = $this->ages->limitOf($actor);
        $taste   = new TasteBuilder($this->config);
        $marks   = $this->marks->titleMarks($profileId);
        $wanted  = array_map(static fn (array $w): string => $w['kind'] . ':' . $w['tmdbId'], $this->marks->wanted($profileId));
        $weights = $this->watchedWeights($actor, $profileId, $taste, $now);
        $titles  = array_map(static fn (array $w): ?Title => $w['title'], $weights);

        // A like or dislike replaces what watching said.
        foreach ($marks as $key => $mark) {
            if ($mark['mark'] !== TitleMark::Hidden) {
                $weights[$key] = [
                    'weight' => $taste->signalWeight($mark['mark'] === TitleMark::Like ? 'like' : 'dislike', self::days($mark['updatedAt'], $now)),
                    'title'  => $titles[$key] ?? null,
                ];
            }
        }

        foreach ($this->onServer->titles($actor, array_keys(array_filter($weights, static fn (array $w): bool => $w['title'] === null))) as $key => $title) {
            $weights[$key]['title'] = $title;
        }

        // A title marked before the account had its age limit still counts, but is never named.
        $elsewhere = array_keys(array_filter($weights, static fn (array $w): bool => $w['title'] === null));

        foreach ($this->ages->verdicts($limit, $elsewhere) as $key => $allowed) {
            if ($allowed !== true) {
                $weights[$key]['explains'] = false;
            }
        }

        if (count(array_filter($weights, static fn (array $w): bool => $w['weight'] > 0)) < $this->config->coldStartSignals) {
            foreach ($this->browser->first($actor, new BrowseQuery([TitleKind::Movie, TitleKind::Show]), self::COLD_START_TITLES) as $title) {
                if (self::markable($title)) {
                    $weights[$title->kind->value . ':' . $title->tmdbId] ??= ['weight' => $this->config->coldStartWeight, 'title' => $title, 'explains' => false];
                }
            }
        }

        $signals     = $this->signals($weights);
        $personMarks = array_map(static fn (array $m): string => $m['mark'] === TitleMark::Like ? 'like' : 'dislike', $this->marks->personMarks($profileId));
        $top         = $taste->build($signals, $personMarks, 0, [])->topPeople();
        $films       = $this->candidates->filmographies($top);
        $lookups     = [];

        foreach ($top as $person) {
            if (! ($films[$person]['fresh'] ?? false)) {
                $lookups[] = ['person', '', $person, null];
            }
        }

        [$pool, $begun, $partNames] = $this->pool($signals, $weights, $films);

        // Never what was marked, wanted or is a signal itself, nor what the account has already.
        $skip = array_flip([...array_keys($marks), ...$wanted, ...array_keys($weights)]);
        $pool = array_diff_key($pool, $skip);
        $pool = array_diff_key($pool, $this->onServer->titles($actor, array_keys($pool)));

        $records = $this->candidates->records(array_map(self::split(...), array_keys($pool)));
        $lookups = [...$lookups, ...$this->recordLookups($weights, $marks, $wanted, $partNames, $records)];
        $today   = $now->format('Y-m-d');
        $inputs  = [];
        $genres  = [];

        foreach ($pool as $key => $entry) {
            $record = $records[$key] ?? null;

            if ($record === null || $record->releaseDate === null || $record->releaseDate > $today || ($record->votes ?? 0) < $this->config->minVotes) {
                continue;
            }

            [$kind, $id] = self::split($key);
            $inputs[]    = new CandidateInput($kind, $id, $record->genreIds, $entry['credits'], $record->rating, $record->votes, $entry['collection']);

            foreach (array_unique($record->genreIds) as $genre) {
                $genres[$genre] = ($genres[$genre] ?? 0) + 1;
            }
        }

        $scored = (new Scorer($this->config))->score($taste->build($signals, $personMarks, count($inputs), $genres), $signals, $inputs, $begun);
        $ages   = $this->ages->verdicts($limit, array_map(static fn (Suggestion $s): string => $s->kind . ':' . $s->tmdbId, $scored));
        $kept   = [];
        $counts = [];

        foreach ($scored as $suggestion) {
            $allowed = $ages[$suggestion->kind . ':' . $suggestion->tmdbId];

            if ($allowed === false || ($counts[$suggestion->kind] ?? 0) >= $this->config->perKind) {
                continue;
            }

            // One whose rating is not known takes a place until it is: no more are asked about than the list holds.
            $counts[$suggestion->kind] = ($counts[$suggestion->kind] ?? 0) + 1;

            if ($allowed === null) {
                $lookups[] = ['candidate', $suggestion->kind, $suggestion->tmdbId, null];
            } else {
                $kept[] = $suggestion;
            }
        }

        $this->store->replace($profileId, $kept, $now, AgeGate::key($limit));

        return new BuildResult(count($kept), $lookups);
    }

    /**
     * What the profile finished watching on the server, by record.
     *
     * @return array<string, array{weight: float, title: Title|null, explains?: bool}>
     */
    private function watchedWeights(Actor $actor, int $profileId, TasteBuilder $taste, DateTimeImmutable $now): array
    {
        $played  = $this->states->played($profileId);
        $plays   = $this->states->playCounts($profileId);
        $visible = $this->catalog->contexts($actor, array_keys($played));
        $found   = [];

        foreach ($played as $id => $state) {
            $title = ($visible[$id] ?? null)?->title;

            if ($title === null || ! self::markable($title) || $state->lastPlayedAt === null) {
                continue;
            }

            $days = self::days($state->lastPlayedAt->format('Y-m-d H:i:sP'), $now);

            if ($title->kind === TitleKind::Movie && $state->state === WatchState::Watched) {
                $weight = $taste->signalWeight('movie', $days, $plays[$id] ?? 1);
            } elseif ($title->kind === TitleKind::Show && $state->watched > 0) {
                $weight = $taste->signalWeight('show', $days, watchedEpisodes: $state->watched);
            } else {
                continue;
            }

            $found[$title->kind->value . ':' . $title->tmdbId] = ['weight' => $weight, 'title' => $title];
        }

        return $found;
    }

    /**
     * @param array<string, array{weight: float, title: Title|null, explains?: bool}> $weights
     *
     * @return list<Signal>
     */
    private function signals(array $weights): array
    {
        $onServer = array_filter(array_map(static fn (array $w): ?int => $w['title']?->id, $weights));
        $facts    = $this->facts->tasteFactsOf(array_values($onServer));
        $elsewhere = array_map(self::split(...), array_keys(array_diff_key($weights, $onServer)));
        $records  = $this->candidates->records($elsewhere);
        $credits  = $this->candidates->creditsIn($elsewhere);
        $signals  = [];

        foreach ($weights as $key => $weight) {
            [$kind, $id] = self::split($key);
            $titleId     = $onServer[$key] ?? null;

            if ($titleId !== null) {
                $fact     = $facts[$titleId] ?? ['genres' => [], 'credits' => [], 'recommends' => []];
                $genreIds = $fact['genres'];
                $people   = array_map(static fn (array $c): PersonCredit => new PersonCredit($c['tmdbId'], $c['role'], $c['order'], null), $fact['credits']);
                $similar  = $fact['recommends'];
            } else {
                $genreIds = $records[$key]->genreIds ?? [];
                $people   = array_map(static fn (array $c): PersonCredit => new PersonCredit($c['tmdbId'], $c['role'], $c['order'], $c['episodes']), $credits[$key] ?? []);
                $similar  = $this->candidates->recommendationsOf($kind, $id);
            }

            $signals[] = new Signal($kind, $id, $weight['weight'], $genreIds, $people, $similar, $weight['explains'] ?? true);
        }

        return $signals;
    }

    /**
     * Candidates: what TMDB recommends beside what the profile liked, the other titles of its top
     * people, and the missing parts of collections it began.
     *
     * @param list<Signal>                                            $signals
     * @param array<string, array{weight: float, title: Title|null, explains?: bool}>  $weights
     * @param array<int, array{fresh: bool, entries: list<array{kind: string, id: int, role: string, order: int|null, episodes: int|null}>}> $films
     *
     * @return array{array<string, array{credits: list<PersonCredit>, collection: int|null}>, array<int, true>, array<string, string>}
     */
    private function pool(array $signals, array $weights, array $films): array
    {
        $pool  = [];
        $begun = [];
        $names = [];

        foreach ($signals as $signal) {
            if ($signal->weight <= 0) {
                continue;
            }

            foreach ($signal->recommends as $id) {
                $pool[$signal->kind . ':' . $id] ??= ['credits' => [], 'collection' => null];
            }

            $title = $weights[$signal->key()]['title'] ?? null;

            if ($title !== null && $title->kind === TitleKind::Movie) {
                $collection = $this->collections->ofMovie($title);

                if ($collection !== null) {
                    $begun[$collection->tmdbId] = true;

                    foreach ($this->collections->missingPartRecords($collection->id) as $part) {
                        $key                       = 'movie:' . $part['tmdb_id'];
                        $pool[$key]              ??= ['credits' => [], 'collection' => null];
                        $pool[$key]['collection'] = $collection->tmdbId;
                        $names[$key]              = $part['name'];
                    }
                }
            }
        }

        foreach ($films as $person => $film) {
            foreach ($film['entries'] as $entry) {
                $key                  = $entry['kind'] . ':' . $entry['id'];
                $pool[$key]         ??= ['credits' => [], 'collection' => null];
                $pool[$key]['credits'][] = new PersonCredit($person, $entry['role'], $entry['order'], $entry['episodes']);
            }
        }

        return [$pool, $begun, $names];
    }

    /**
     * Own records worth fetching: liked titles that are not on the server (their
     * recommendations), wanted titles, and missing collection parts without a record.
     *
     * @param array<string, array{weight: float, title: Title|null, explains?: bool}> $weights
     * @param array<string, array{mark: TitleMark, updatedAt: string}> $marks
     * @param list<string>                                             $wanted
     * @param array<string, string>                                    $partNames
     * @param array<string, mixed>                                     $records
     *
     * @return list<array{string, string, int, string|null}>
     */
    private function recordLookups(array $weights, array $marks, array $wanted, array $partNames, array $records): array
    {
        $found = [];
        $keys  = [...$wanted];

        foreach ($marks as $key => $mark) {
            if ($mark['mark'] === TitleMark::Like && ($weights[$key]['title'] ?? null) === null) {
                $keys[] = $key;
            }
        }

        foreach (array_unique($keys) as $key) {
            [$kind, $id] = self::split($key);

            if (! $this->candidates->isFresh($kind, $id)) {
                $found[] = ['candidate', $kind, $id, null];
            }
        }

        foreach ($partNames as $key => $name) {
            if (! isset($records[$key])) {
                $found[] = ['candidate', 'movie', self::split($key)[1], $name];
            }
        }

        return $found;
    }

    /** A movie or show TMDB knows: what can be a signal. */
    public static function markable(Title $title): bool
    {
        return in_array($title->kind, [TitleKind::Movie, TitleKind::Show], true)
            && $title->metadataState === MetadataState::Matched
            && $title->tmdbId !== null;
    }

    /** @return array{string, int} kind and TMDB id of "movie:603" */
    public static function split(string $key): array
    {
        [$kind, $id] = explode(':', $key, 2);

        return [$kind, (int) $id];
    }

    private static function days(string $at, DateTimeImmutable $now): int
    {
        $then = new DateTimeImmutable($at, new DateTimeZone('UTC'));

        return max(0, intdiv($now->getTimestamp() - $then->getTimestamp(), 86400));
    }
}
