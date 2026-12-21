<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use InvalidArgumentException;

/** What members would like to be added, and what the administrator answered. */
final class TitleRequests
{
    public const MAX_OPEN = 10;
    public const MAX_LENGTH = 200;
    public const STATUSES = ['open', 'done', 'declined'];

    /** Triggered with the request's text (string) after a request was stored. */
    public const ADDED = 'activity_title_requested';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** @throws InvalidArgumentException with a lang key of Browse.requests.* as its message */
    public function add(int $userId, string $text): void
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Browse.requests.errText');
        }

        // Counted and inserted in one statement: parallel requests cannot pass the cap together.
        $table = $this->db->prefixTable('title_requests');
        $this->db->query(
            "INSERT INTO {$table} (user_id, text) SELECT ?, ?
             WHERE (SELECT COUNT(*) FROM {$table} WHERE user_id = ? AND status = 'open') < ?",
            [$userId, $text, $userId, self::MAX_OPEN],
        );

        if ($this->db->affectedRows() === 0) {
            throw new InvalidArgumentException('Browse.requests.errMany');
        }

        Events::trigger(self::ADDED, $text);
    }

    /** @return list<array{id: int, text: string, status: string, createdAt: string}> */
    public function of(int $userId): array
    {
        $rows = $this->db->table('title_requests')->where('user_id', $userId)->orderBy('id', 'DESC')->limit(50)->get()->getResultArray();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'text' => (string) $r['text'], 'status' => (string) $r['status'], 'createdAt' => (string) $r['created_at'],
        ], $rows);
    }

    /** @return list<array{id: int, username: string, text: string, status: string, createdAt: string}> Open ones first. */
    public function all(): array
    {
        $users = $this->db->prefixTable(config('Auth')->tables['users']);
        $rows  = $this->db->query(
            "SELECT r.id, r.text, r.status, r.created_at, u.username FROM title_requests AS r
             JOIN {$users} AS u ON u.id = r.user_id
             ORDER BY (r.status = 'open') DESC, r.id DESC LIMIT 200",
        )->getResultArray();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'username' => (string) $r['username'], 'text' => (string) $r['text'],
            'status' => (string) $r['status'], 'createdAt' => (string) $r['created_at'],
        ], $rows);
    }

    public function openCount(): int
    {
        return (int) $this->db->table('title_requests')->where('status', 'open')->countAllResults();
    }

    public function setStatus(int $id, string $status): bool
    {
        if (! in_array($status, self::STATUSES, true)) {
            return false;
        }

        $this->db->table('title_requests')->where('id', $id)->update(['status' => $status, 'updated_at' => gmdate('Y-m-d H:i:s')]);

        return $this->db->affectedRows() > 0;
    }
}
