<?php

declare(strict_types=1);

namespace Modules\Library\Repositories;

use Closure;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Throwable;

abstract class Repository
{
    public function __construct(protected readonly BaseConnection $db)
    {
    }

    /**
     * Runs the work in one transaction; any exception rolls all of it back.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        $this->db->transException(true)->transBegin();

        try {
            $result = $work();
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            while ($this->db->transDepth > 0 && $this->db->transRollback()) {
                // Once per level of nesting.
            }

            $this->db->resetTransStatus();

            throw $e;
        } finally {
            $this->db->transException(false);
        }
    }

    protected function table(string $name): string
    {
        return $this->db->prefixTable($name);
    }

    /**
     * @param list<mixed> $binds
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(string $sql, array $binds = []): array
    {
        $result = $this->db->query($sql, $binds);

        // Only reachable with DBDebug off; otherwise the driver has thrown.
        if ($result === false) {
            throw new DatabaseException('Library query failed.');
        }

        return $result->getResultArray();
    }

    /**
     * @param list<mixed> $binds
     *
     * @return array<string, mixed>|null
     */
    protected function row(string $sql, array $binds = []): ?array
    {
        return $this->rows($sql, $binds)[0] ?? null;
    }

    /**
     * @param list<mixed> $binds
     */
    protected function execute(string $sql, array $binds = []): void
    {
        if ($this->db->query($sql, $binds) === false) {
            throw new DatabaseException('Library query failed.');
        }
    }

    /**
     * Stored text holds no NUL bytes and no invalid UTF-8, which messages about
     * odd file names or process output can contain.
     */
    protected function cleanText(?string $text, int $limit = 2000): ?string
    {
        return $text === null ? null : mb_substr(str_replace("\0", '', mb_scrub($text, 'UTF-8')), 0, $limit, 'UTF-8');
    }
}
