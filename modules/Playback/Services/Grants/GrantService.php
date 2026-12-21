<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Grants;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use InvalidArgumentException;
use Modules\Identity\Services\AuditLog;
use Modules\Playback\Services\Sessions\AccessState;
use Modules\Playback\Services\Sessions\PlaybackAccess;
use Modules\Playback\Services\Sessions\SessionOwner;

/**
 * Playback grants: short-lived, revocable bearer tokens bound to one media file.
 * Only the SHA-256 of a token is stored.
 */
final class GrantService
{
    private const TABLE          = 'playback_sessions';
    private const TOKEN_PATTERN  = '/^pmsg_[A-Za-z0-9_-]{43}$/D';
    private const UUID_PATTERN   = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
    private const TOUCH_INTERVAL = 15;
    private const MODES          = ['direct', 'remux', 'audio_transcode', 'video_transcode'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly MediaPathResolver $paths,
        private readonly int $idleSeconds,
        private readonly int $lifetimeSeconds,
        private readonly PlaybackAccess $access,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * Without an owner this is a trial grant of the command line, bound to a path
     * only. Web requests always pass one, after checking its access.
     *
     * @param int|null $audioChannels most channels of transcoded audio
     * @param int|null $videoHeight   tallest picture of transcoded video
     *
     * @throws InvalidArgumentException when the path is not a file inside a media root
     */
    public function issue(
        string $rootKey,
        string $relativePath,
        string $target = 'browser',
        string $mode = 'direct',
        ?int $audioStream = null,
        ?SessionOwner $owner = null,
        int $startOffsetMs = 0,
        ?int $audioChannels = null,
        ?int $subtitleId = null,
        ?int $videoHeight = null,
    ): IssuedGrant {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Unsupported playback mode.');
        }

        $file = $this->paths->resolve($rootKey, $relativePath);

        if ($file === null) {
            throw new InvalidArgumentException('Not a file inside an allowed media root.');
        }

        $token = 'pmsg_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id    = $this->uuid();
        $now   = $this->now();

        $this->db->table(self::TABLE)->insert([
            'id'             => $id,
            'token_hash'     => hash('sha256', $token),
            'media_root_key' => $file->rootKey,
            // An owned session keeps the catalog's path, to notice when the file moves.
            'relative_path'  => $owner === null ? $file->relativePath : $relativePath,
            'target'         => $target,
            'mode'               => $mode,
            'audio_stream_index' => $audioStream,
            'audio_channels'     => $audioChannels,
            'start_offset_ms'    => $startOffsetMs,
            'subtitle_id'        => $subtitleId,
            'video_height'       => $videoHeight,
            'user_id'            => $owner?->userId,
            'profile_id'         => $owner?->profileId,
            'media_file_id'      => $owner?->mediaFileId,
            'auth_mark'          => $owner?->mark,
            'web_session_hash'   => $owner?->webSession,
            'created_at'     => $this->timestamp($now),
            'last_seen_at'   => $this->timestamp($now),
            'expires_at'     => $this->timestamp($now + $this->lifetimeSeconds),
        ]);

        return new IssuedGrant($id, $token, $now + $this->lifetimeSeconds);
    }

    /** Returns the file a Direct Play token grants access to, or null when it must be refused. */
    public function resolve(string $token): ?MediaFile
    {
        $grant = $this->authorize($token);

        return $grant?->mode === 'direct' ? $grant->file : null;
    }

    /**
     * Validates a token of any mode.
     *
     * @param bool $inUse record the request as use of the grant, which also keeps a stream running
     */
    public function authorize(string $token, bool $inUse = true): ?PlaybackGrant
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        $row = $this->db->table(self::TABLE)
            ->where('token_hash', hash('sha256', $token))
            ->get()
            ->getRow();

        if ($row === null || $row->revoked_at !== null) {
            return null;
        }

        if ($this->isExpired($row) || ($row->user_id !== null && $this->accessState($row) !== AccessState::Allowed)) {
            return null;
        }

        $now = $this->now();

        // Players send many requests; avoid a write for each one.
        if ($inUse && $now - strtotime($row->last_seen_at) >= self::TOUCH_INTERVAL) {
            $this->db->table(self::TABLE)->where('id', $row->id)->update(['last_seen_at' => $this->timestamp($now)]);
        }

        $file = $this->paths->resolve($row->media_root_key, $row->relative_path);

        return $file === null ? null : new PlaybackGrant(
            $row->id,
            $row->mode,
            $row->status,
            (int) $row->generation,
            $file,
            $row->media_file_id === null ? null : (int) $row->media_file_id,
            $row->profile_id === null ? null : (int) $row->profile_id,
            $row->target,
            $row->user_id === null ? null : (int) $row->user_id,
        );
    }

    /**
     * The session of an account's profile, or null when there is none it may use:
     * unknown, someone else's, revoked, expired or no longer permitted. A
     * session whose file cannot be reached right now is still its owner's to
     * read and stop.
     */
    public function owned(string $id, int $userId, int $profileId): ?object
    {
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            return null;
        }

        $row = $this->db->table(self::TABLE)
            ->where(['id' => $id, 'user_id' => $userId, 'profile_id' => $profileId, 'revoked_at' => null])
            ->get()
            ->getRow();

        return $row === null || $this->isExpired($row) || $this->accessState($row) === AccessState::Lost ? null : $row;
    }

    /** Whether the file of an owned session can be streamed at this moment. */
    public function canStream(object $session): bool
    {
        return $this->accessState($session) === AccessState::Allowed
            && $this->paths->resolve($session->media_root_key, $session->relative_path) !== null;
    }

    /**
     * HLS sessions, used recently, that occupy a stream slot or wait for one.
     *
     * @param int|null    $userId only those of this account
     * @param string|null $mode   only those of this playback mode
     */
    public function busyStreams(int $recentSeconds, ?string $exceptId = null, ?int $userId = null, ?string $mode = null): int
    {
        $now     = $this->now();
        $builder = $this->db->table(self::TABLE)
            ->where('mode !=', 'direct')
            ->where('revoked_at', null)
            ->whereIn('status', ['created', 'active'])
            ->where('expires_at >', $this->timestamp($now))
            ->where('last_seen_at >', $this->timestamp($now - $recentSeconds));

        if ($exceptId !== null) {
            $builder->where('id !=', $exceptId);
        }

        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }

        if ($mode !== null) {
            $builder->where('mode', $mode);
        }

        return $builder->countAllResults();
    }

    /**
     * The media files an account is watching right now, in any mode, Direct Play included: a
     * session counts while it was seen within the idle window and has not ended. Several
     * sessions of one file (a retry, a reload, a seek) are one stream.
     *
     * @return list<int>
     */
    public function watching(int $userId, int $recentSeconds): array
    {
        $now  = $this->now();
        $rows = $this->db->table(self::TABLE)
            ->select('media_file_id')->distinct()
            ->where('user_id', $userId)
            ->where('revoked_at', null)
            ->whereIn('status', ['created', 'active'])
            ->where('expires_at >', $this->timestamp($now))
            ->where('last_seen_at >', $this->timestamp($now - $recentSeconds))
            ->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['media_file_id'], $rows);
    }

    /**
     * Ends every session of an account, after a password reset for example.
     *
     * @return int number of sessions revoked
     */
    public function revokeAccount(int $userId, string $reason = 'sign_out'): int
    {
        return $this->revokeWhere($userId, [], $reason);
    }

    /**
     * Ends the sessions one browser of an account started, when it signs out.
     *
     * @return int number of sessions revoked
     */
    public function revokeWebSession(int $userId, string $webSession): int
    {
        return $this->revokeWhere($userId, ['web_session_hash' => $webSession], 'sign_out');
    }

    /**
     * Ends every cast session, when casting is switched off.
     *
     * @return int number of sessions revoked
     */
    public function revokeCasts(): int
    {
        $this->db->table(self::TABLE)
            ->where('target', 'cast')
            ->where('revoked_at', null)
            ->update(['revoked_at' => $this->timestamp($this->now())]);

        return $this->db->affectedRows();
    }

    /**
     * Ends every session that converts video, when that is switched off.
     *
     * @return int number of sessions revoked
     */
    public function revokeVideoTranscodes(): int
    {
        $this->db->table(self::TABLE)
            ->where('mode', 'video_transcode')
            ->where('revoked_at', null)
            ->update(['revoked_at' => $this->timestamp($this->now())]);

        return $this->db->affectedRows();
    }

    /**
     * Deletes sessions that were revoked, expired or left idle this long ago.
     *
     * @return int number of sessions deleted
     */
    public function prune(int $keepSeconds): int
    {
        $before = $this->now() - max(0, $keepSeconds);

        $this->db->table(self::TABLE)
            ->where('revoked_at <', $this->timestamp($before))
            ->orWhere('expires_at <', $this->timestamp($before))
            ->orWhere('last_seen_at <', $this->timestamp($before - $this->idleSeconds))
            ->delete();

        return $this->db->affectedRows();
    }

    /** @param array<string, string> $only further columns the sessions must match */
    private function revokeWhere(int $userId, array $only, string $reason): int
    {
        $this->db->table(self::TABLE)
            ->where(['user_id' => $userId] + $only)
            ->where('revoked_at', null)
            ->update(['revoked_at' => $this->timestamp($this->now())]);

        $count = $this->db->affectedRows();

        if ($count > 0) {
            $this->audit->record('playback.revoked', $userId, context: ['reason' => $reason, 'sessions' => $count]);
        }

        return $count;
    }

    /** Asks the supervisor to restart a stream it stopped for inactivity. */
    public function wake(string $id): void
    {
        $this->db->table(self::TABLE)
            ->where('id', $id)
            ->where('status', 'idle')
            ->update(['status' => 'created', 'last_seen_at' => $this->timestamp($this->now())]);
    }

    /** Restarts an HLS session at another position in the file. The token stays valid. */
    public function seek(string $id, int $positionMs): bool
    {
        if (preg_match(self::UUID_PATTERN, $id) !== 1 || $positionMs < 0) {
            return false;
        }

        $this->db->table(self::TABLE)
            ->set('generation', 'generation + 1', false)
            ->set([
                'status'           => 'created',
                'start_offset_ms'  => $positionMs,
                'actual_offset_ms' => null,
                'error'            => null,
                'last_seen_at'     => $this->timestamp($this->now()),
            ])
            ->where('id', $id)
            ->where('mode !=', 'direct')
            ->where('revoked_at', null)
            ->update();

        return $this->db->affectedRows() === 1;
    }

    /**
     * @return array<string, int|string|null>|null
     */
    public function state(string $id): ?array
    {
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            return null;
        }

        return $this->db->table(self::TABLE)
            ->select('mode, status, generation, start_offset_ms, actual_offset_ms, error')
            ->where('id', $id)
            ->get()
            ->getRowArray();
    }

    public function revoke(string $id): bool
    {
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            return false;
        }

        $this->db->table(self::TABLE)
            ->where('id', $id)
            ->where('revoked_at', null)
            ->update(['revoked_at' => $this->timestamp($this->now())]);

        return $this->db->affectedRows() === 1;
    }

    /** Ends a session at the request of the player that holds its token. */
    public function release(string $id, string $address): void
    {
        if (! $this->revoke($id)) {
            return;
        }

        $userId = $this->db->table(self::TABLE)->select('user_id')->where('id', $id)->get()->getRow()?->user_id;

        $this->audit->record('playback.revoked', $userId === null ? null : (int) $userId, address: $address, context: [
            'reason'  => 'stopped',
            'session' => $id,
        ]);
    }

    private function isExpired(object $row): bool
    {
        $now = $this->now();

        return $now >= strtotime($row->expires_at) || $now >= strtotime($row->last_seen_at) + $this->idleSeconds;
    }

    /** Revokes the session when its owner has lost the right to it. */
    private function accessState(object $row): AccessState
    {
        $state = $this->access->check($row);

        if ($state === AccessState::Lost && $this->revoke($row->id)) {
            $this->audit->record('playback.revoked', (int) $row->user_id, context: [
                'reason'  => 'access_lost',
                'session' => $row->id,
            ]);
        }

        return $state;
    }

    private function now(): int
    {
        return Time::now('UTC')->getTimestamp();
    }

    private function timestamp(int $unixTime): string
    {
        return gmdate('Y-m-d H:i:sP', $unixTime);
    }

    private function uuid(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
