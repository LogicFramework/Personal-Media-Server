<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use Modules\Library\Repositories\Repository;

/**
 * The sources themselves; for now only what other parts of the module ask of them.
 */
final class SourceRepository extends Repository
{
    /** Whether an administrator allowed this source's pages to be sent to an AI provider. */
    public function aiAllowed(int $sourceId): bool
    {
        $row = $this->row('SELECT ai_allowed FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$sourceId]);

        return $row !== null && ($row['ai_allowed'] === true || $row['ai_allowed'] === 't');
    }

    public function allowAi(int $sourceId, bool $allowed): void
    {
        $this->execute('UPDATE ' . $this->table('external_sources') . ' SET ai_allowed = ? WHERE id = ?', [$allowed ? 'true' : 'false', $sourceId]);
    }
}
