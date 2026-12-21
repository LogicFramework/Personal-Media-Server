<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * Used when no module says what files show: then nothing can be shown to be within an age
 * limit, so a limited account plays nothing rather than everything.
 */
final class ClosedGate implements FileGate
{
    public function allowed(AgeLimit $limit, array $fileIds): array
    {
        return [];
    }
}
