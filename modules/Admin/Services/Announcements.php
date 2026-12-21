<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Modules\Activity\Services\Notifications;
use Modules\Admin\Jobs\AnnounceJob;
use Modules\Admin\Jobs\DeliverNotificationJob;
use Modules\Jobs\Services\JobQueue;

/**
 * Turns what happened into messages for the notification targets (ADM-09) and queues one delivery
 * job per target and message; nothing is sent while a page is being answered.
 *
 * A message names titles, years, kinds, season and episode numbers, and links to a page of this
 * server (which still needs a sign-in). It never says who watched, requested or owns anything.
 * New titles are read after a cursor, so a missed event is caught by the next run, and a target
 * added later does not get what happened before it.
 */
final class Announcements
{
    private const CURSOR = 'Integrations.announcedThrough';

    /** Gathers the link jobs of one scan into one run. */
    private const GATHER_SECONDS = 60;

    /** Names listed in one message; the rest are counted. */
    private const NAMES = 10;

    /** Notifications read in one run. */
    private const BATCH = 300;

    public function __construct(
        private readonly NotificationTargets $targets,
        private readonly JobQueue $queue,
        private readonly Notifications $notifications,
    ) {
    }

    /** After new notifications: a run is queued when a target wants titles or updates. */
    public function queueRun(): void
    {
        if ($this->targets->subscribedTo('titles') !== [] || $this->targets->subscribedTo('updates') !== []) {
            $this->queue->push(AnnounceJob::TYPE, delaySeconds: self::GATHER_SECONDS, dedupeKey: AnnounceJob::TYPE);
        }
    }

    /** A target added now starts with what happens from now on. */
    public function startCursor(): void
    {
        if (service('settings')->get(self::CURSOR) === null) {
            service('settings')->set(self::CURSOR, $this->notifications->latestId());
        }
    }

    /**
     * Worker: queues the messages for what was recorded after the cursor and moves it on.
     *
     * @return int messages queued
     */
    public function run(): int
    {
        $cursor = service('settings')->get(self::CURSOR);

        if ($cursor === null || $this->targets->all() === []) {
            service('settings')->set(self::CURSOR, $this->notifications->latestId());

            return 0;
        }

        $queued = 0;
        $cursor = (int) $cursor;

        do {
            $read = $this->notifications->since($cursor, self::BATCH);

            foreach ($this->messages($read['entries']) as $message) {
                $queued += $this->deliver($message);
            }

            $more   = $read['through'] > $cursor;
            $cursor = $read['through'];
            service('settings')->set(self::CURSOR, $cursor);
        } while ($more);

        return $queued;
    }

    /** A member asked for a title: its text only, never who asked. */
    public function requestAdded(string $text): void
    {
        $this->deliver([
            'event' => 'requests',
            'title' => lang('Admin.integrations.message.requestTitle'),
            'text'  => $text,
            'url'   => $this->link('admin/requests'),
            'items' => [],
        ]);
    }

    /** @return bool false for an unknown target */
    public function test(int $targetId): bool
    {
        if ($this->targets->find($targetId) === null) {
            return false;
        }

        $this->push($targetId, [
            'event' => 'test',
            'title' => lang('Admin.integrations.message.testTitle'),
            'text'  => lang('Admin.integrations.message.testText'),
            'url'   => $this->link(''),
            'items' => [],
        ]);

        return true;
    }

    /**
     * New movies of a run make one message; the episodes of each show and day one each; a newer
     * version one.
     *
     * @param list<array{kind: string, title: array<string, mixed>|null, episodes: list<array<string, mixed>>, version: string|null}> $entries
     *
     * @return list<array<string, mixed>>
     */
    public function messages(array $entries): array
    {
        $messages = [];
        $movies   = [];

        foreach ($entries as $entry) {
            if ($entry['kind'] === 'update') {
                $messages[] = [
                    'event' => 'updates',
                    'title' => lang('Admin.integrations.message.updateTitle'),
                    'text'  => lang('Admin.integrations.message.updateText', [(string) $entry['version']]),
                    'url'   => $this->link('admin/update'),
                    'items' => [['kind' => 'update', 'version' => $entry['version']]],
                ];
            } elseif ($entry['kind'] === 'movie' && $entry['title'] !== null) {
                $movies[] = $entry['title'];
            } elseif ($entry['title'] !== null) {
                $show       = $entry['title'];
                $episodes   = array_map(static fn (array $e): array => [
                    'season'  => $e['season_number'],
                    'episode' => $e['episode_number'],
                    'name'    => $e['name'],
                ], $entry['episodes']);
                $codes      = array_map(static fn (array $e): string => sprintf('S%02dE%02d', (int) $e['season'], (int) $e['episode']), $episodes);
                $messages[] = [
                    'event' => 'titles',
                    'title' => lang('Admin.integrations.message.episodesTitle', [$this->named($show)]),
                    'text'  => lang('Admin.integrations.message.episodesText', [count($episodes), $this->listed($codes)]),
                    'url'   => $this->link('titles/' . $show['id']),
                    'items' => [['kind' => 'show', 'name' => $show['name'], 'year' => $show['year'], 'url' => $this->link('titles/' . $show['id']), 'episodes' => $episodes]],
                ];
            }
        }

        if ($movies !== []) {
            array_unshift($messages, [
                'event' => 'titles',
                'title' => lang('Admin.integrations.message.moviesTitle', [count($movies)]),
                'text'  => $this->listed(array_map($this->named(...), $movies)),
                'url'   => $this->link(count($movies) === 1 ? 'titles/' . $movies[0]['id'] : 'movies'),
                'items' => array_map(fn (array $m): array => ['kind' => 'movie', 'name' => $m['name'], 'year' => $m['year'], 'url' => $this->link('titles/' . $m['id'])], $movies),
            ]);
        }

        return $messages;
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return int deliveries queued
     */
    private function deliver(array $message): int
    {
        $ids = $this->targets->subscribedTo((string) $message['event']);

        foreach ($ids as $id) {
            $this->push($id, $message);
        }

        return count($ids);
    }

    /** @param array<string, mixed> $message */
    private function push(int $targetId, array $message): void
    {
        $message['server'] = $this->link('');
        $this->queue->push(DeliverNotificationJob::TYPE, ['target_id' => $targetId, 'message' => $message]);
    }

    /** @param array<string, mixed> $title */
    private function named(array $title): string
    {
        return (string) $title['name'] . ($title['year'] === null ? '' : ' (' . $title['year'] . ')');
    }

    /** @param list<string> $names */
    private function listed(array $names): string
    {
        $shown = implode(', ', array_slice($names, 0, self::NAMES));

        return count($names) > self::NAMES ? lang('Admin.integrations.message.more', [$shown, count($names) - self::NAMES]) : $shown;
    }

    private function link(string $path): string
    {
        return rtrim(config('App')->baseURL, '/') . '/' . $path;
    }
}
