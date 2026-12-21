<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * Used when no module says what files show: then nothing can be shown to be within an age
 * limit or given by a grant of single titles, so a limited account plays nothing rather than
 * everything, and a grant of single titles plays nothing beyond the libraries granted.
 */
final class ClosedGate implements FileGate
{
    public function allowed(AgeLimit $limit, array $fileIds): array
    {
        return [];
    }

    public function granted(array $scopes, array $fileIds): array
    {
        return [];
    }
}
