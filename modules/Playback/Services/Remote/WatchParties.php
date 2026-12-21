<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Remote;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\Profile;
use Modules\Library\Services\LibraryException;
use Modules\Library\Services\PlayableFiles;
use Modules\Playback\Services\Sessions\PlaybackAccess;
use Modules\Playback\Services\Sessions\PlaybackException;

/**
 * Watching one file together. A party only holds where the file is and whether it plays; each
 * member plays it through their own session, so access is checked for every member as for any
 * playback (rule 4). Anyone in the party may play, pause or move; the last change wins.
 */
class WatchParties
{
    /** A party nobody has looked at for this long is over. */
    private const IDLE_MS = 6 * 3600 * 1000;

    /** A member not heard from for this long is no longer listed as watching. */
    private const AWAY_MS = 15_000;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly PlayableFiles $files,
    ) {
    }

    /**
     * Starts a party for a file the account may play, with the account in it.
     *
     * @return string the party's code
     */
    public function create(User $account, Profile $profile, int $fileId, int $positionMs): string
    {
        $this->playable($account, $fileId);
        $now  = self::now();
        $code = bin2hex(random_bytes(8));

        $this->db->query(
            "INSERT INTO {$this->t('watch_parties')} (code, host_user_id, media_file_id, playing, position_ms, changed_at_ms, changed_by, revision, created_at, expires_at_ms)
             VALUES (?, ?, ?, 0, ?, ?, ?, 0, ?, ?)",
            [$code, (int) $account->id, $fileId, max(0, $positionMs), $now, (int) $account->id, gmdate('Y-m-d H:i:s'), $now + self::IDLE_MS],
        );
        $this->join($account, $profile, $code);

        return $code;
    }

    /**
     * Joins the account to a party whose file it may play.
     *
     * @return int the file of the party
     *
     * @throws PlaybackException not found: no such party, it is over, or the file is not for this account
     */
    public function join(User $account, Profile $profile, string $code): int
    {
        $party = $this->party($code);
        $this->playable($account, (int) $party['media_file_id']);

        $this->db->query(
            "INSERT INTO {$this->t('watch_party_members')} (party_id, user_id, name, seen_at_ms) VALUES (?, ?, ?, ?)
             ON CONFLICT (party_id, user_id) DO UPDATE SET name = excluded.name, seen_at_ms = excluded.seen_at_ms",
            [(int) $party['id'], (int) $account->id, mb_substr($profile->name, 0, 100), self::now()],
        );

        return (int) $party['media_file_id'];
    }

    /**
     * Where the party is, for a member.
     *
     * @return array{code: string, media_file_id: int, playing: bool, position_ms: int, changed_at_ms: int, changed_by: int|null, revision: int, now_ms: int, members: list<array{name: string, you: bool}>}
     */
    public function state(User $account, string $code): array
    {
        $party = $this->member($account, $code);
        $now   = self::now();

        $this->db->query("UPDATE {$this->t('watch_party_members')} SET seen_at_ms = ? WHERE party_id = ? AND user_id = ?", [$now, (int) $party['id'], (int) $account->id]);
        $this->db->query("UPDATE {$this->t('watch_parties')} SET expires_at_ms = ? WHERE id = ?", [$now + self::IDLE_MS, (int) $party['id']]);

        $members = $this->db->query(
            "SELECT user_id, name FROM {$this->t('watch_party_members')} WHERE party_id = ? AND seen_at_ms >= ? ORDER BY name, user_id",
            [(int) $party['id'], $now - self::AWAY_MS],
        )->getResultArray();

        return [
            'code'          => (string) $party['code'],
            'media_file_id' => (int) $party['media_file_id'],
            'playing'       => (int) $party['playing'] === 1,
            'position_ms'   => (int) $party['position_ms'],
            'changed_at_ms' => (int) $party['changed_at_ms'],
            'changed_by'    => $party['changed_by'] === null ? null : (int) $party['changed_by'],
            'revision'      => (int) $party['revision'],
            'now_ms'        => $now,
            'members'       => array_map(static fn (array $m): array => ['name' => (string) $m['name'], 'you' => (int) $m['user_id'] === (int) $account->id], $members),
        ];
    }

    /**
     * A member played, paused or moved.
     *
     * @param array<string, mixed> $input `playing` (bool) and `position_ms` (whole number)
     *
     * @return array<string, mixed> the new state, as state() gives it
     */
    public function change(User $account, string $code, array $input): array
    {
        $party = $this->member($account, $code);

        if (! is_bool($input['playing'] ?? null) || ! is_int($input['position_ms'] ?? null) || $input['position_ms'] < 0) {
            throw PlaybackException::invalid(is_bool($input['playing'] ?? null) ? 'position_ms' : 'playing');
        }

        $this->db->query(
            "UPDATE {$this->t('watch_parties')} SET playing = ?, position_ms = ?, changed_at_ms = ?, changed_by = ?, revision = revision + 1 WHERE id = ?",
            [$input['playing'] ? 1 : 0, $input['position_ms'], self::now(), (int) $account->id, (int) $party['id']],
        );

        return $this->state($account, $code);
    }

    /** The account leaves; the party ends with its last member. */
    public function leave(User $account, string $code): void
    {
        $party = $this->member($account, $code);
        $this->db->query("DELETE FROM {$this->t('watch_party_members')} WHERE party_id = ? AND user_id = ?", [(int) $party['id'], (int) $account->id]);
        $this->db->query(
            "DELETE FROM {$this->t('watch_parties')} WHERE id = ? AND NOT EXISTS (SELECT 1 FROM {$this->t('watch_party_members')} WHERE party_id = ?)",
            [(int) $party['id'], (int) $party['id']],
        );
    }

    /** Whether a code is shaped like one this server gives. */
    public static function isCode(string $code): bool
    {
        return preg_match('/^[0-9a-f]{16}$/D', $code) === 1;
    }

    /** @return array<string, mixed> */
    private function party(string $code): array
    {
        $row = self::isCode($code)
            ? $this->db->query("SELECT * FROM {$this->t('watch_parties')} WHERE code = ? AND expires_at_ms > ?", [$code, self::now()])->getRowArray()
            : null;

        return $row ?? throw PlaybackException::notFound();
    }

    /** @return array<string, mixed> the party, when the account joined it and may still play its file */
    private function member(User $account, string $code): array
    {
        $party  = $this->party($code);
        $joined = $this->db->query(
            "SELECT 1 FROM {$this->t('watch_party_members')} WHERE party_id = ? AND user_id = ?",
            [(int) $party['id'], (int) $account->id],
        )->getRowArray();

        if ($joined === null) {
            throw PlaybackException::notFound();
        }

        $this->playable($account, (int) $party['media_file_id']);

        return $party;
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
