<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use Modules\Activity\Repositories\NotificationRepository;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\Title;
use Modules\Library\Services\Actor;

/**
 * The header bell (docs/UI-UX.md, Notifications): new movies and episodes, and for administrators a
 * newer version of the server. One row per event for the whole server; who hears of a title is
 * decided when the list is read, by what the account may see then, so a grant given or taken back
 * later is followed at once. What each account has read is kept per account.
 */
final class Notifications
{
    /**
     * Triggered, without arguments, after new rows were stored. Listeners must accept repeats and
     * misses: what is new is what lies after the last row they handled (since()).
     */
    public const RECORDED = 'activity_notifications_recorded';

    /** Only what happened in this many days is listed and counted. */
    public const WINDOW_DAYS = 30;

    /** Rows older than this are deleted. */
    private const KEEP_DAYS = 90;

    /** Entries of a list, after the episodes of a show and day are put together. */
    public const ENTRIES = 30;

    /** Rows read for one list. */
    private const ROWS = 300;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly NotificationRepository $rows,
    ) {
    }

    /**
     * Announces the movies and episodes a library gained in the window and not announced yet.
     * Repeats change nothing, so it may answer every link of the library.
     */
    public function recordAdded(int $libraryId): void
    {
        $before = $this->rows->latestId();
        $this->rows->addTitles($this->catalog->addedSince($libraryId, $this->ago(self::WINDOW_DAYS)));
        $this->rows->pruneBefore($this->ago(self::KEEP_DAYS));
        $this->announceAfter($before);
    }

    /** Announces a newer version to the administrators, once per version. */
    public function recordUpdate(string $version): void
    {
        $version = trim($version);

        if ($version !== '' && mb_strlen($version) <= 60) {
            $before = $this->rows->latestId();
            $this->rows->addUpdate($version, $this->ago(0));
            $this->announceAfter($before);
        }
    }

    public function unread(Actor $actor): int
    {
        return $this->rows->unread($actor->userId, $actor->isAdmin, $this->catalog->visibleIds($actor), $this->ago(self::WINDOW_DAYS));
    }

    /**
     * Newest first. The episodes of one show added on one day are one entry.
     *
     * @return list<array{
     *     ids: list<int>, kind: string, created_at: string, read: bool,
     *     title: array<string, mixed>|null, episodes: list<array<string, mixed>>, version: string|null
     * }> kind: movie, episodes or update; created_at in UTC, ISO 8601
     */
    public function feed(Actor $actor): array
    {
        $rows     = $this->rows->visible($actor->userId, $actor->isAdmin, $this->catalog->visibleIds($actor), $this->ago(self::WINDOW_DAYS), self::ROWS);
        $titleIds = array_values(array_filter(array_column($rows, 'title_id'), static fn (?int $id): bool => $id !== null));
        $contexts = $titleIds === [] ? [] : $this->catalog->contexts($actor, $titleIds);
        $entries  = [];

        foreach ($rows as $row) {
            $base = ['ids' => [$row['id']], 'created_at' => $this->iso($row['created_at']), 'read' => $row['read'], 'title' => null, 'episodes' => [], 'version' => null];

            if ($row['kind'] === 'update') {
                $entries['u' . $row['id']] = ['kind' => 'update', 'version' => $row['version']] + $base;

                continue;
            }

            $context = $contexts[(int) $row['title_id']] ?? null;

            if ($context === null) {
                continue;
            }

            if ($row['kind'] === 'movie') {
                $entries['m' . $row['id']] = ['kind' => 'movie', 'title' => $this->describe($context->title)] + $base;

                continue;
            }

            $key     = 's' . $context->top->id . ':' . substr($row['created_at'], 0, 10);
            $episode = $context->title;
            $item    = ['id' => $episode->id, 'name' => $episode->name, 'season_number' => $episode->seasonNumber, 'episode_number' => $episode->episodeNumber];

            if (isset($entries[$key])) {
                $entries[$key]['ids'][]      = $row['id'];
                $entries[$key]['episodes'][] = $item;
                $entries[$key]['read']       = $entries[$key]['read'] && $row['read'];

                continue;
            }

            $entries[$key] = ['kind' => 'episodes', 'title' => $this->describe($context->top), 'episodes' => [$item]] + $base;
        }

        $list = [];

        foreach (array_slice(array_values($entries), 0, self::ENTRIES) as $entry) {
            usort($entry['episodes'], static fn (array $a, array $b): int => [$a['season_number'], $a['episode_number']] <=> [$b['season_number'], $b['episode_number']]);
            $list[] = [
                'ids'        => $entry['ids'],
                'kind'       => $entry['kind'],
                'created_at' => $entry['created_at'],
                'read'       => $entry['read'],
                'title'      => $entry['title'],
                'episodes'   => $entry['episodes'],
                'version'    => $entry['version'],
            ];
        }

        return $list;
    }

    /** @param list<int> $ids notifications the account does not hear of are simply not shown */
    public function markRead(Actor $actor, array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids !== []) {
            $this->rows->markRead($actor->userId, $ids);
        }
    }

    public function markAllRead(Actor $actor): void
    {
        $this->rows->markAll($actor->userId);
    }

    /** The newest notification's id, where a reader of since() starts; 0 when there is none. */
    public function latestId(): int
    {
        return $this->rows->latestId();
    }

    /**
     * What was recorded after a notification, for the whole server, as an administrator sees it
     * (no account's state): for messages that leave the server (ADM-09). The episodes of one show
     * added on one day are one entry, as in feed(); titles deleted since are left out.
     *
     * @return array{through: int, entries: list<array{
     *     kind: string, title: array<string, mixed>|null, episodes: list<array<string, mixed>>, version: string|null
     * }>} through: the last row read, where the next call starts
     */
    public function since(int $afterId, int $limit = self::ROWS): array
    {
        $rows     = $this->rows->after($afterId, $limit);
        $titleIds = array_values(array_filter(array_column($rows, 'title_id'), static fn (?int $id): bool => $id !== null));
        $contexts = $titleIds === [] ? [] : $this->catalog->contexts(new Actor(0, true), $titleIds);
        $entries  = [];

        foreach ($rows as $row) {
            $base    = ['title' => null, 'episodes' => [], 'version' => null];
            $context = $row['title_id'] === null ? null : $contexts[$row['title_id']] ?? null;

            if ($row['kind'] === 'update') {
                $entries['u' . $row['id']] = ['kind' => 'update', 'version' => $row['version']] + $base;
            } elseif ($context !== null && $row['kind'] === 'movie') {
                $entries['m' . $row['id']] = ['kind' => 'movie', 'title' => $this->describe($context->title)] + $base;
            } elseif ($context !== null) {
                $key     = 's' . $context->top->id . ':' . substr($row['created_at'], 0, 10);
                $episode = $context->title;
                $entries[$key] ??= ['kind' => 'episodes', 'title' => $this->describe($context->top)] + $base;
                $entries[$key]['episodes'][] = ['id' => $episode->id, 'name' => $episode->name, 'season_number' => $episode->seasonNumber, 'episode_number' => $episode->episodeNumber];
            }
        }

        foreach ($entries as &$entry) {
            usort($entry['episodes'], static fn (array $a, array $b): int => [$a['season_number'], $a['episode_number']] <=> [$b['season_number'], $b['episode_number']]);
        }

        unset($entry);

        return ['through' => $rows === [] ? $afterId : $rows[count($rows) - 1]['id'], 'entries' => array_values($entries)];
    }

    private function announceAfter(int $before): void
    {
        if ($this->rows->latestId() > $before) {
            Events::trigger(self::RECORDED);
        }
    }

    /** @return array<string, mixed> */
    private function describe(Title $title): array
    {
        return ['id' => $title->id, 'kind' => $title->kind->value, 'name' => $title->name, 'year' => $title->year];
    }

    private function ago(int $days): string
    {
        return Time::now('UTC')->subDays($days)->format('Y-m-d H:i:s');
    }

    private function iso(string $at): string
    {
        return Time::parse($at, 'UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
