<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * Where a picture made from an episode's own file is kept. Implemented by the module that keeps
 * the pictures; a picture from its source always goes before one from the file.
 */
interface EpisodeStills
{
    /**
     * @param array<int, string> $sources what each picture would be made from, by episode title id
     *
     * @return list<int> the episodes that have no picture, or one made from something else
     */
    public function wanted(array $sources): array;

    /** @param string|null $jpeg null when no picture could be made; not asked again for this source */
    public function store(int $titleId, string $source, ?string $jpeg): void;
}
