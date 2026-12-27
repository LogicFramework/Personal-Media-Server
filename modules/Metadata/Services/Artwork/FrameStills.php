<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use Config\Database;
use Modules\Catalog\Services\EpisodeStills;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Repositories\ImageRepository;

/**
 * Keeps the frames taken from episode files among the pictures, so that pages, apps and Cast get
 * them like any other.
 */
final class FrameStills implements EpisodeStills
{
    public function wanted(array $sources): array
    {
        return (new ImageRepository(Database::connect()))->framesWanted($sources);
    }

    public function store(int $titleId, string $source, ?string $jpeg): void
    {
        $store = service('artworkStore');

        if ($store === null) {
            return;
        }

        $file = null;

        try {
            $file = $jpeg === null ? null : $store->write($titleId . '|still|' . $source, $jpeg);
        } catch (InvalidResponseException) {
            // Recorded as tried, like a file FFmpeg could not read.
        }

        (new ImageRepository(Database::connect()))->saveFrame($titleId, $source, $file);
    }
}
