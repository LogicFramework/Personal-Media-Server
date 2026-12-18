<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use InvalidArgumentException;
use Modules\Jobs\Config\Jobs;
use RuntimeException;
use Throwable;

/**
 * Database job queue (ADR-02, ADR-18). All times come from the database clock.
 *
 * No statement uses RETURNING (PHP's SQLite3 extension runs it twice). A claim is a
 * transaction that selects and then updates; a transaction begins immediate, so only
 * one claims at a time.
 *
 * A reserved job carries a random reservation token. Every later write by the
 * worker is conditional on it, so a worker whose job was recovered and given
 * to another one can no longer change it.
 */
final class JobQueue
{
    private const MAX_ERROR_LENGTH = 2000;

    private readonly string $table;

    private readonly Dialect $sql;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Jobs $config,
    ) {
        $this->table = $db->prefixTable('jobs');
        $this->sql   = Dialect::of($db);
    }

    /**
     * Adds a job. With a de-duplication key, nothing is added while a job
     * with that key is queued or running; its id is returned instead.
     *
     * @param array<array-key, mixed> $payload
     * @param int                     $priority higher runs first
     */
    public function push(
        string $type,
        array $payload = [],
        string $queue = 'default',
        int $priority = 0,
        ?int $maxAttempts = null,
        int $delaySeconds = 0,
        ?string $dedupeKey = null,
    ): PushResult {
        $maxAttempts ??= $this->config->maxAttempts;

        if ($type === '' || $queue === '' || $dedupeKey === '' || $maxAttempts < 1 || $delaySeconds < 0) {
            throw new InvalidArgumentException('Invalid job.');
        }

        $json = json_encode($payload === [] ? (object) [] : $payload, JSON_THROW_ON_ERROR);

        // The active duplicate can finish between the insert and the lookup,
        // in which case the insert is simply tried again.
        for ($try = 0; $try < 3; $try++) {
            $inserted = $this->write(
                "INSERT INTO {$this->table} (queue, type, payload, priority, max_attempts, available_at, dedupe_key)
                 VALUES (?, ?, ?, ?, ?, {$this->sql->nowPlusSeconds()}, ?)
                 ON CONFLICT (dedupe_key) WHERE dedupe_key IS NOT NULL AND status IN ('queued', 'running')
                 DO NOTHING",
                [$queue, $type, $json, $priority, $maxAttempts, $delaySeconds, $dedupeKey],
            );

            if ($inserted > 0) {
                return new PushResult($this->db->insertID(), true);
            }

            $row = $this->row(
                "SELECT id FROM {$this->table} WHERE dedupe_key = ? AND status IN ('queued', 'running')",
                [$dedupeKey],
            );

            if ($row !== null) {
                return new PushResult((int) $row['id'], false);
            }
        }

        throw new RuntimeException('Could not add the job.');
    }

    /**
     * Whether a job with this de-duplication key is queued or running.
     */
    public function isActive(string $dedupeKey): bool
    {
        return $this->row("SELECT id FROM {$this->table} WHERE dedupe_key = ? AND status IN ('queued', 'running')", [$dedupeKey]) !== null;
    }

    public function find(int $id): ?Job
    {
        $row = $this->row("SELECT * FROM {$this->table} WHERE id = ?", [$id]);

        return $row === null ? null : Job::fromRow($row);
    }

    /**
     * Takes the next due job of the given queues: highest priority, then
     * longest waiting. Rows locked by other workers are skipped, so no two
     * workers get the same job and none waits for another.
     *
     * @param list<string> $queues
     */
    public function reserve(array $queues = ['default']): ?Job
    {
        if ($queues === []) {
            throw new InvalidArgumentException('At least one queue is required.');
        }

        $list = array_values($queues);
        $due  = "SELECT id FROM {$this->table}
                WHERE status = 'queued' AND queue IN ? AND available_at <= {$this->sql->now()}
                ORDER BY priority DESC, available_at, id
                LIMIT 1";

        // Idle workers poll often: nothing due is answered without taking the write lock.
        if ($this->row($due, [$list]) === null) {
            return null;
        }

        return $this->atomic(function () use ($due, $list): ?Job {
            $next = $this->row($due, [$list]);

            if ($next === null) {
                return null;
            }

            $this->write(
                "UPDATE {$this->table}
                 SET status = 'running', attempts = attempts + 1, reservation = ?, progress = 0, note = NULL,
                     reserved_at = {$this->sql->now()}, heartbeat_at = {$this->sql->now()}, updated_at = {$this->sql->now()}
                 WHERE id = ?",
                [bin2hex(random_bytes(16)), $next['id']],
            );

            $row = $this->row("SELECT * FROM {$this->table} WHERE id = ?", [$next['id']]);

            return $row === null ? null : Job::fromRow($row);
        });
    }

    /**
     * Records that the worker is alive, and optionally its progress.
     *
     * @return bool|null whether cancellation was requested; null when the reservation is lost
     */
    public function heartbeat(Job $job, ?int $progress = null, ?string $note = null): ?bool
    {
        return $this->atomic(function () use ($job, $progress, $note): ?bool {
            $updated = $this->write(
                "UPDATE {$this->table}
                 SET heartbeat_at = {$this->sql->now()}, updated_at = {$this->sql->now()},
                     progress = COALESCE(?, progress), note = COALESCE(?, note)
                 WHERE id = ? AND status = 'running' AND reservation = ?",
                [$progress === null ? null : max(0, min(100, $progress)), $note === null ? null : mb_substr($this->cleanError($note), 0, 100, 'UTF-8'), $job->id, $job->reservation],
            );

            if ($updated === 0) {
                return null;
            }

            $row = $this->row("SELECT CASE WHEN cancel_requested_at IS NULL THEN 0 ELSE 1 END AS cancel_requested FROM {$this->table} WHERE id = ?", [$job->id]);

            return $row !== null && (int) $row['cancel_requested'] === 1;
        });
    }

    /**
     * @return JobStatus|null the new status; null when the reservation is lost
     */
    public function complete(Job $job): ?JobStatus
    {
        return $this->finish($job, "status = 'done', progress = 100, error = NULL");
    }

    /**
     * Queues the job again after a delay, or fails it when no attempt is left
     * or the failure is permanent. A job whose cancellation was requested is
     * cancelled instead.
     *
     * @return JobStatus|null the new status; null when the reservation is lost
     */
    public function fail(Job $job, string $error, bool $permanent = false): ?JobStatus
    {
        $retry = ! $permanent && $job->attempts < $job->maxAttempts;

        return $this->finish(
            $job,
            "status = CASE WHEN cancel_requested_at IS NOT NULL THEN 'cancelled' ELSE ? END,
             available_at = {$this->sql->nowPlusSeconds()}, error = ?",
            [
                ($retry ? JobStatus::Queued : JobStatus::Failed)->value,
                $retry ? $this->retryDelay($job->attempts) : 0,
                $this->cleanError($error),
            ],
        );
    }

    /**
     * @return JobStatus|null the new status; null when the reservation is lost
     */
    public function markCancelled(Job $job): ?JobStatus
    {
        return $this->finish($job, "status = 'cancelled'");
    }

    /**
     * Hands an unfinished job back, for example on shutdown. The interrupted
     * run does not count as an attempt.
     *
     * @param int $delaySeconds before it is due again; 0 keeps its place
     *
     * @return JobStatus|null the new status; null when the reservation is lost
     */
    public function release(Job $job, int $delaySeconds = 0): ?JobStatus
    {
        $delay = $delaySeconds > 0 ? ', available_at = ' . $this->sql->nowPlusSeconds() : '';

        return $this->finish(
            $job,
            "status = CASE WHEN cancel_requested_at IS NOT NULL THEN 'cancelled' ELSE 'queued' END,
             attempts = attempts - 1{$delay}",
            $delaySeconds > 0 ? [$delaySeconds] : [],
        );
    }

    /**
     * Cancels a queued job at once. A running job is only asked to stop; it
     * becomes cancelled when its handler notices.
     *
     * @return bool false when the job is not queued or running
     */
    public function cancel(int $id): bool
    {
        return $this->write(
            "UPDATE {$this->table}
             SET status = CASE WHEN status = 'queued' THEN 'cancelled' ELSE status END,
                 cancel_requested_at = {$this->sql->now()}, updated_at = {$this->sql->now()}
             WHERE id = ? AND status IN ('queued', 'running')",
            [$id],
        ) > 0;
    }

    /**
     * Queues a failed or cancelled job again with a fresh set of attempts.
     *
     * @return bool false when the job is not failed or cancelled, or an active job has its key
     */
    public function retry(int $id): bool
    {
        try {
            return $this->write(
                "UPDATE {$this->table} AS j
                 SET status = 'queued', attempts = 0, progress = 0, error = NULL, reservation = NULL,
                     reserved_at = NULL, heartbeat_at = NULL, cancel_requested_at = NULL,
                     available_at = {$this->sql->now()}, updated_at = {$this->sql->now()}
                 WHERE j.id = ? AND j.status IN ('failed', 'cancelled')
                   AND NOT EXISTS (
                       SELECT 1 FROM {$this->table} AS other
                       WHERE other.dedupe_key = j.dedupe_key AND other.status IN ('queued', 'running')
                   )",
                [$id],
            ) > 0;
        } catch (DatabaseException $e) {
            // The framework has no exception of its own for this; the index name
            // is in the message whatever the server language is.
            if (! str_contains($e->getMessage(), 'jobs_dedupe_active') && ! str_contains($e->getMessage(), 'jobs.dedupe_key')) {
                throw $e;
            }

            // A job with the same key was pushed at the same moment.
            return false;
        }
    }

    /**
     * Failed jobs, newest first, for retrying them all.
     *
     * @return list<int>
     */
    public function failedIds(int $limit = 1000): array
    {
        $rows = $this->db->query("SELECT id FROM {$this->table} WHERE status = 'failed' ORDER BY id DESC LIMIT ?", [$limit]);

        if ($rows === false) {
            throw new DatabaseException($this->failure());
        }

        return array_map(static fn (array $row): int => (int) $row['id'], $rows->getResultArray());
    }

    /**
     * Deletes every failed job except the newest job of a schedule entry,
     * because the scheduler reads from it when the entry last ran (as prune does).
     *
     * @return int number of jobs deleted
     */
    public function deleteFailed(): int
    {
        return $this->write(
            "DELETE FROM {$this->table} AS j
             WHERE j.status = 'failed'
               AND NOT (
                     COALESCE(j.dedupe_key, '') LIKE ?
                     AND NOT EXISTS (
                         SELECT 1 FROM {$this->table} AS newer
                         WHERE newer.dedupe_key = j.dedupe_key AND newer.id > j.id
                     )
                 )",
            [Scheduler::KEY_PREFIX . '%'],
        );
    }

    /**
     * Recovers running jobs whose worker stopped reporting: queued again in
     * their old place, failed when no attempt is left, or cancelled when that was requested.
     *
     * @return int number of jobs recovered
     */
    public function recoverStale(?int $olderThanSeconds = null): int
    {
        return $this->write(
            "UPDATE {$this->table}
             SET status = CASE
                     WHEN cancel_requested_at IS NOT NULL THEN 'cancelled'
                     WHEN attempts >= max_attempts THEN 'failed'
                     ELSE 'queued'
                 END,
                 error = ?, reservation = NULL, updated_at = {$this->sql->now()}
             WHERE status = 'running' AND heartbeat_at < {$this->sql->nowMinus('seconds')}",
            ['The worker stopped responding.', $olderThanSeconds ?? $this->config->staleAfter],
        );
    }

    /**
     * Deletes old finished jobs. The newest job of each schedule entry stays,
     * because the scheduler reads from it when the entry last ran.
     *
     * @return int number of jobs deleted
     */
    public function prune(): int
    {
        return $this->write(
            "DELETE FROM {$this->table} AS j
             WHERE (
                     (j.status IN ('done', 'cancelled') AND j.updated_at < {$this->sql->nowMinus('days')})
                     OR (j.status = 'failed' AND j.updated_at < {$this->sql->nowMinus('days')})
                 )
               AND NOT (
                     COALESCE(j.dedupe_key, '') LIKE ?
                     AND NOT EXISTS (
                         SELECT 1 FROM {$this->table} AS newer
                         WHERE newer.dedupe_key = j.dedupe_key AND newer.id > j.id
                     )
                 )",
            [$this->config->keepFinishedDays, $this->config->keepFailedDays, Scheduler::KEY_PREFIX . '%'],
        );
    }

    /**
     * Seconds to wait after the given failed attempt.
     */
    public function retryDelay(int $attempt): int
    {
        // The exponent is capped to keep the multiplication within integers.
        return min($this->config->retryMaxDelay, $this->config->retryBaseDelay * 2 ** min(20, max(0, $attempt - 1)));
    }

    /**
     * Ends the reservation of a running job.
     *
     * @param list<mixed> $binds
     */
    private function finish(Job $job, string $set, array $binds = []): ?JobStatus
    {
        return $this->atomic(function () use ($job, $set, $binds): ?JobStatus {
            $updated = $this->write(
                "UPDATE {$this->table}
                 SET {$set}, reservation = NULL, updated_at = {$this->sql->now()}
                 WHERE id = ? AND status = 'running' AND reservation = ?",
                [...$binds, $job->id, $job->reservation],
            );

            if ($updated === 0) {
                return null;
            }

            $row = $this->row("SELECT status FROM {$this->table} WHERE id = ?", [$job->id]);

            return $row === null ? null : JobStatus::from($row['status']);
        });
    }

    /**
     * The database rejects NUL bytes and invalid UTF-8, which messages about
     * odd file names or process output can contain.
     */
    private function cleanError(string $error): string
    {
        return mb_substr(str_replace("\0", '', mb_scrub($error, 'UTF-8')), 0, self::MAX_ERROR_LENGTH, 'UTF-8');
    }

    /**
     * Runs the work in a transaction: on SQLite the only writer meanwhile.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function atomic(callable $work): mixed
    {
        $this->db->transBegin();

        try {
            $result = $work();
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * @param list<mixed> $binds
     *
     * @return array<string, mixed>|null
     */
    private function row(string $sql, array $binds): ?array
    {
        $result = $this->db->query($sql, $binds);

        // Only reachable with DBDebug off; otherwise the driver has thrown.
        if ($result === false) {
            throw new DatabaseException($this->failure());
        }

        return $result->getResultArray()[0] ?? null;
    }

    /**
     * @param list<mixed> $binds
     *
     * @return int number of rows changed
     */
    private function write(string $sql, array $binds): int
    {
        if ($this->db->query($sql, $binds) === false) {
            throw new DatabaseException($this->failure());
        }

        return $this->db->affectedRows();
    }

    /** The message of the failed query, so that a log line says why (the binds are never included). */
    private function failure(): string
    {
        $error = $this->db->error();

        return 'Job queue query failed: ' . (trim((string) ($error['message'] ?? '')) ?: 'the driver gave no reason') . '.';
    }
}
