<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Remote;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Shield\Entities\User;
use Modules\Library\Services\LibraryException;
use Modules\Library\Services\PlayableFiles;
use Modules\Playback\Services\Sessions\PlaybackAccess;
use Modules\Playback\Services\Sessions\PlaybackException;

/**
 * A phone as the remote of a player of the same account. An open player page registers, says
 * every two seconds what it plays and where it is, and takes the commands a phone left for it.
 * Only the account's own players are seen or controlled; another account's are not there at all.
 *
 * Its own small store rather than a role in a watch party: a party is one shared place that every
 * member follows with equal rights, while a remote sends commands one way to one player and needs
 * to know its tracks, its intro and whether a next episode follows. A phone is not a viewer.
 */
class RemotePlayers
{
    /** A player not heard from for this long is no longer listed. */
    public const AWAY_MS = 15_000;

    /** Players and commands older than this are deleted. */
    private const KEPT_MS = 6 * 3600 * 1000;

    /** Commands a player may have waiting; a phone pressing on and on fills no table. */
    private const MAX_WAITING = 20;

    /** What a phone may ask, and whether it carries a number. */
    public const COMMANDS = [
        'play' => false, 'pause' => false, 'seek' => true, 'skip' => true, 'skip_marker' => false,
        'next' => false, 'audio' => true, 'subtitle' => true,
    ];

    private const TEXT = 200;

    private const TRACKS = 64;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly PlayableFiles $files,
    ) {
    }

    /**
     * A player page opened a file the account may play.
     *
     * @param array<array-key, mixed> $state as report() takes it
     *
     * @return string the player's id
     *
     * @throws PlaybackException not found for a file the account may not play, invalid for a broken state
     */
    public function register(User $account, int $fileId, array $state): string
    {
        $this->playable($account, $fileId);
        $clean = self::state($state);
        $now   = self::now();
        $id    = bin2hex(random_bytes(8));

        $this->db->query("DELETE FROM {$this->t('remote_players')} WHERE seen_at_ms < ?", [$now - self::KEPT_MS]);
        $this->db->query(
            "INSERT INTO {$this->t('remote_players')} (id, user_id, media_file_id, state, seen_at_ms, created_at) VALUES (?, ?, ?, ?, ?, ?)",
            [$id, (int) $account->id, $fileId, json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $now, gmdate('Y-m-d H:i:s')],
        );

        return $id;
    }

    /**
     * A player says where it is, and takes the commands waiting for it, oldest first.
     *
     * @param array<array-key, mixed> $state
     *
     * @return list<array{command: string, value: int|null}>
     *
     * @throws PlaybackException not found: no such player of this account
     */
    public function report(User $account, string $id, array $state): array
    {
        $player = $this->player($account, $id);
        $clean  = self::state($state);

        $this->db->transStart();
        $this->db->query(
            "UPDATE {$this->t('remote_players')} SET state = ?, seen_at_ms = ? WHERE id = ?",
            [json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), self::now(), $player['id']],
        );
        $rows = $this->db->query(
            "SELECT id, command, value FROM {$this->t('remote_commands')} WHERE player_id = ? ORDER BY id",
            [$player['id']],
        )->getResultArray();
        $this->db->query("DELETE FROM {$this->t('remote_commands')} WHERE player_id = ?", [$player['id']]);
        $this->db->transComplete();

        return array_map(static fn (array $row): array => [
            'command' => (string) $row['command'],
            'value'   => $row['value'] === null ? null : (int) $row['value'],
        ], $rows);
    }

    /**
     * The account's players heard from lately, the most recent first.
     *
     * @return list<array<string, mixed>> each with `id`, `media_file_id`, `seen_ms_ago` and the state the player gave
     */
    public function active(User $account): array
    {
        $now  = self::now();
        $rows = $this->db->query(
            "SELECT id, media_file_id, state, seen_at_ms FROM {$this->t('remote_players')}
             WHERE user_id = ? AND seen_at_ms >= ? ORDER BY seen_at_ms DESC, id",
            [(int) $account->id, $now - self::AWAY_MS],
        )->getResultArray();
        $players = [];

        foreach ($rows as $row) {
            // A file the account may no longer play is no longer controlled either.
            try {
                $this->playable($account, (int) $row['media_file_id']);
            } catch (PlaybackException) {
                continue;
            }

            $state     = json_decode((string) $row['state'], true);
            $players[] = [
                'id'            => (string) $row['id'],
                'media_file_id' => (int) $row['media_file_id'],
                'seen_ms_ago'   => max(0, $now - (int) $row['seen_at_ms']),
            ] + (is_array($state) ? $state : []);
        }

        return $players;
    }

    /**
     * A phone asks a player to do something.
     *
     * @throws PlaybackException not found: no such player of this account, or it went away; invalid command or value
     */
    public function command(User $account, string $id, string $command, mixed $value): void
    {
        $player = $this->player($account, $id);

        if ((int) $player['seen_at_ms'] < self::now() - self::AWAY_MS) {
            throw PlaybackException::notFound();
        }

        if (! array_key_exists($command, self::COMMANDS)) {
            throw PlaybackException::invalid('command');
        }

        $number = null;

        if (self::COMMANDS[$command]) {
            $ok = is_int($value) && match ($command) {
                'seek'     => $value >= 0,
                'skip'     => $value >= -3600 && $value <= 3600 && $value !== 0,
                'audio'    => $value >= 0,
                'subtitle' => $value >= 0, // 0 turns subtitles off
                default    => false,
            };

            if (! $ok) {
                throw PlaybackException::invalid('value');
            }

            $number = $value;
        }

        $waiting = (int) ($this->db->query("SELECT count(*) AS n FROM {$this->t('remote_commands')} WHERE player_id = ?", [$player['id']])->getRow()->n ?? 0);

        if ($waiting >= self::MAX_WAITING) {
            // The oldest give way: the newest press is the one meant.
            $this->db->query(
                "DELETE FROM {$this->t('remote_commands')} WHERE id IN (SELECT id FROM {$this->t('remote_commands')} WHERE player_id = ? ORDER BY id LIMIT ?)",
                [$player['id'], $waiting - self::MAX_WAITING + 1],
            );
        }

        $this->db->query(
            "INSERT INTO {$this->t('remote_commands')} (player_id, command, value, created_at_ms) VALUES (?, ?, ?, ?)",
            [$player['id'], $command, $number, self::now()],
        );
    }

    /** The player page was left. */
    public function close(User $account, string $id): void
    {
        $player = $this->player($account, $id);
        $this->db->query("DELETE FROM {$this->t('remote_players')} WHERE id = ?", [$player['id']]);
    }

    /** Whether an id is shaped like one this server gives. */
    public static function isId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{16}$/D', $id) === 1;
    }

    /**
     * What a player may say about itself, cut to size; anything else is dropped.
     *
     * @param array<array-key, mixed> $state
     *
     * @return array{title: string, subtitle: string, playing: bool, position_ms: int, duration_ms: int|null,
     *               audio: list<array{index: int, label: string, selected: bool}>,
     *               subtitles: list<array{id: int, label: string, selected: bool}>,
     *               marker: string|null, has_next: bool}
     *
     * @throws PlaybackException invalid for a state without the essentials
     */
    public static function state(array $state): array
    {
        if (! is_bool($state['playing'] ?? null)) {
            throw PlaybackException::invalid('playing');
        }

        if (! is_int($state['position_ms'] ?? null) || $state['position_ms'] < 0) {
            throw PlaybackException::invalid('position_ms');
        }

        $text     = static fn (mixed $value): string => is_string($value) ? mb_substr(trim(str_replace("\0", '', mb_scrub($value, 'UTF-8'))), 0, self::TEXT) : '';
        $duration = $state['duration_ms'] ?? null;
        $tracks   = static function (mixed $list, string $key) use ($text): array {
            $found = [];

            foreach (is_array($list) ? array_slice(array_values($list), 0, self::TRACKS) : [] as $track) {
                if (is_array($track) && is_int($track[$key] ?? null) && $track[$key] >= 0) {
                    $found[] = [$key => $track[$key], 'label' => $text($track['label'] ?? ''), 'selected' => ($track['selected'] ?? false) === true];
                }
            }

            return $found;
        };

        return [
            'title'       => $text($state['title'] ?? ''),
            'subtitle'    => $text($state['subtitle'] ?? ''),
            'playing'     => $state['playing'],
            'position_ms' => $state['position_ms'],
            'duration_ms' => is_int($duration) && $duration > 0 ? $duration : null,
            'audio'       => $tracks($state['audio'] ?? null, 'index'),
            'subtitles'   => $tracks($state['subtitles'] ?? null, 'id'),
            'marker'      => in_array($state['marker'] ?? null, ['intro', 'credits'], true) ? $state['marker'] : null,
            'has_next'    => ($state['has_next'] ?? false) === true,
        ];
    }

    /** @return array<string, mixed> the player, when it is the account's */
    private function player(User $account, string $id): array
    {
        $row = self::isId($id)
            ? $this->db->query("SELECT * FROM {$this->t('remote_players')} WHERE id = ? AND user_id = ?", [$id, (int) $account->id])->getRowArray()
            : null;

        return $row ?? throw PlaybackException::notFound();
    }

    private function playable(User $account, int $fileId): void
    {
        try {
            $this->files->find(PlaybackAccess::actor($account), $fileId);
        } catch (LibraryException) {
            throw PlaybackException::notFound();
        }
    }

    private static function now(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private function t(string $name): string
    {
        return $this->db->prefixTable($name);
    }
}
