<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use Closure;
use Modules\Activity\Services\ImportedViewing;
use Modules\Activity\Services\ProgressService;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\ProfileService;
use Modules\Library\Services\Actor;

/**
 * The worker's part of an import (ADM-10): read the source's users, or read each mapped user's
 * history, match it and hand it to Activity, which decides what changes (as a dry run for the
 * preview). Nothing here writes activity itself.
 */
final class WatchImportRunner
{
    public function __construct(
        private readonly WatchImports $runs,
        private readonly HistoryMatcher $matcher,
        private readonly ProgressService $progress,
        private readonly AccountService $accounts,
        private readonly ProfileService $profiles,
    ) {
    }

    /**
     * @param Closure(): void $tick keeps the job alive
     *
     * @throws ImportSourceException
     */
    public function users(int $runId, WatchSource $source, Closure $tick): void
    {
        $tick();
        $this->runs->connected($runId, $source->users());
    }

    /**
     * @param Closure(): void       $tick keeps the job alive
     * @param Closure(string): void $note what the job is doing, without names or addresses
     *
     * @return array{users: list<array<string, mixed>>, unmatched: list<string>, unmatched_total: int}
     *
     * @throws ImportSourceException
     */
    public function read(int $runId, WatchSource $source, bool $dryRun, Closure $tick, Closure $note): array
    {
        $state = $this->runs->state($runId);
        $run   = $this->runs->find($runId);

        if ($state === null || $run === null) {
            return ['users' => [], 'unmatched' => [], 'unmatched_total' => 0];
        }

        $names     = array_column($run['users'], 'name', 'id');
        $users     = [];
        $unmatched = [];
        $position  = 0;

        foreach ($state['mapping'] as $sourceUser => $accountId) {
            $note(sprintf('user %d of %d', ++$position, count($state['mapping'])));

            try {
                $account = $this->accounts->get($accountId);
            } catch (IdentityException) {
                // Deleted since the mapping: nothing goes anywhere.
                continue;
            }

            $actor   = new Actor($accountId, $account->inGroup(AccountService::ROLE_ADMIN));
            $profile = $this->profiles->identity($account)->id;
            $byKind  = ['movie' => [], 'episode' => []];
            $missed  = 0;
            $read    = 0;

            foreach ($source->items((string) $sourceUser, $tick) as $item) {
                $read++;
                $titles = $this->matcher->match($item);

                if ($titles === []) {
                    $missed++;
                    $unmatched[$item->label()] = true;

                    continue;
                }

                foreach ($titles as $titleId) {
                    $viewing                         = new ImportedViewing($titleId, $item->played, $item->positionMs, $item->durationMs, $item->lastPlayedAt, $item->playCount);
                    $byKind[$item->kind][$titleId] = self::stronger($byKind[$item->kind][$titleId] ?? null, $viewing);
                }
            }

            $movies   = $this->progress->import($actor, $profile, array_values($byKind['movie']), $dryRun);
            $episodes = $this->progress->import($actor, $profile, array_values($byKind['episode']), $dryRun);

            $users[] = [
                'source_id'    => (string) $sourceUser,
                'source_name'  => (string) ($names[$sourceUser] ?? ''),
                'account_id'   => $accountId,
                'account_name' => (string) $account->username,
                'read'         => $read,
                'movies'       => $movies['watched'],
                'episodes'     => $episodes['watched'],
                'resumed'      => $movies['resumed'] + $episodes['resumed'],
                'kept'         => $movies['kept'] + $episodes['kept'],
                'too_short'    => $movies['too_short'] + $episodes['too_short'],
                'hidden'       => $movies['hidden'] + $episodes['hidden'],
                'unmatched'    => $missed,
            ];
        }

        $list = array_keys($unmatched);
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);

        return ['users' => $users, 'unmatched' => array_slice($list, 0, WatchImports::MAX_UNMATCHED), 'unmatched_total' => count($list)];
    }

    /** Of two reports of one title: played over started, then the later, then the further. */
    private static function stronger(?ImportedViewing $a, ImportedViewing $b): ImportedViewing
    {
        if ($a === null || $b->watched !== $a->watched) {
            return $a === null || $b->watched ? $b : $a;
        }

        if ($a->lastPlayedAt != $b->lastPlayedAt) {
            return ($b->lastPlayedAt?->getTimestamp() ?? 0) > ($a->lastPlayedAt?->getTimestamp() ?? 0) ? $b : $a;
        }

        return $b->positionMs > $a->positionMs ? $b : $a;
    }
}
