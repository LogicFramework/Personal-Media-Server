<?php

declare(strict_types=1);

namespace Modules\Activity\Repositories;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use DateTimeInterface;

/**
 * Queries of the activity tables.
 */
abstract class Repository
{
    public function __construct(protected readonly BaseConnection $db)
    {
    }

    protected function table(string $name): string
    {
        return $this->db->prefixTable($name);
    }

    protected function timestamp(DateTimeInterface $at): string
    {
        // Microseconds: the order of two reports within a second matters.
        return $at->format('Y-m-d H:i:s.uP');
    }

    /**
     * @param list<mixed> $binds
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(string $sql, array $binds): array
    {
        $result = $this->db->query($sql, $binds);

        // Only reachable with DBDebug off; otherwise the driver has thrown.
        if ($result === false) {
            throw new DatabaseException('Activity query failed.');
        }

        return $result->getResultArray();
    }

    /**
     * @param list<mixed> $binds
     */
    protected function execute(string $sql, array $binds): void
    {
        if ($this->db->query($sql, $binds) === false) {
            throw new DatabaseException('Activity query failed.');
        }
    }
}
