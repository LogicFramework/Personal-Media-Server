<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/** Without a module that keeps pictures, none is made. */
final class NoEpisodeStills implements EpisodeStills
{
    public function wanted(array $sources): array
    {
        return [];
    }

    public function store(int $titleId, string $source, ?string $jpeg): void
    {
    }
}
