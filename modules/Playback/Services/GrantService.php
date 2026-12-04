<?php

declare(strict_types=1);

namespace Modules\Playback\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use InvalidArgumentException;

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
    private const MODES          = ['direct', 'remux', 'audio_transcode'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly MediaPathResolver $paths,
        private readonly int $idleSeconds,
        private readonly int $lifetimeSeconds,
    ) {
    }

    /**
     * @throws InvalidArgumentException when the path is not a file inside a media root
     */
    public function issue(
        string $rootKey,
        string $relativePath,
        string $target = 'browser',
        string $mode = 'direct',
        ?int $audioStream = null,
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
            'relative_path'  => $file->relativePath,
            'target'         => $target,
            'mode'               => $mode,
            'audio_stream_index' => $audioStream,
            'created_at'     => $this->timestamp($now),
            'last_seen_at'   => $this->timestamp($now),
            'expires_at'     => $this->timestamp($now + $this->lifetimeSeconds),
        ]);

        return new IssuedGrant($id, $token);
    }

    /** Returns the file a Direct Play token grants access to, or null when it must be refused. */
    public function resolve(string $token): ?MediaFile
    {
        $grant = $this->authorize($token);

        return $grant?->mode === 'direct' ? $grant->file : null;
    }

    /** Validates a token of any mode and records that it is in use. */
    public function authorize(string $token): ?PlaybackGrant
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

        $now      = $this->now();
        $lastSeen = strtotime($row->last_seen_at);

        if ($now >= strtotime($row->expires_at) || $now >= $lastSeen + $this->idleSeconds) {
            return null;
        }

        // Players send many requests; avoid a write for each one.
        if ($now - $lastSeen >= self::TOUCH_INTERVAL) {
            $this->db->table(self::TABLE)->where('id', $row->id)->update(['last_seen_at' => $this->timestamp($now)]);
        }

        $file = $this->paths->resolve($row->media_root_key, $row->relative_path);

        return $file === null ? null : new PlaybackGrant($row->id, $row->mode, $row->status, (int) $row->generation, $file);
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
