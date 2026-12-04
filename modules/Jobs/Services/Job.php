<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

/**
 * A snapshot of one row of the jobs table.
 */
final readonly class Job
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public function __construct(
        public int $id,
        public string $queue,
        public string $type,
        public array $payload,
        public JobStatus $status,
        public int $priority,
        public int $attempts,
        public int $maxAttempts,
        public string $availableAt,
        public ?string $reservation,
        public bool $cancelRequested,
        public int $progress,
        public ?string $dedupeKey,
        public ?string $error,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            $row['queue'],
            $row['type'],
            json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR),
            JobStatus::from($row['status']),
            (int) $row['priority'],
            (int) $row['attempts'],
            (int) $row['max_attempts'],
            $row['available_at'],
            $row['reservation'],
            $row['cancel_requested_at'] !== null,
            (int) $row['progress'],
            $row['dedupe_key'],
            $row['error'],
        );
    }
}
