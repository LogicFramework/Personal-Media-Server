<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Modules\Identity\Services\AuditLog;

/**
 * What an administrator says about a file (REC-06), recorded. The web pages
 * and the API both go through here; like CatalogCorrection it trusts its
 * caller.
 */
class FileCorrections
{
    public function __construct(
        private readonly CatalogCorrection $corrections,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * @return int the movie the file now is
     *
     * @throws CorrectionException
     */
    public function movie(int $actorId, int $fileId, string $name, ?int $year, int $part, ?string $address): int
    {
        $title = $this->corrections->assignMovie($fileId, $name, $year, $part);
        $this->record('movie', $actorId, $fileId, $address);

        return $title;
    }

    /**
     * @param list<int> $episodes
     *
     * @return int the show the file now holds episodes of
     *
     * @throws CorrectionException
     */
    public function episodes(int $actorId, int $fileId, string $name, ?int $year, int $season, array $episodes, ?string $address): int
    {
        $show = $this->corrections->assignEpisodes($fileId, $name, $year, $season, $episodes);
        $this->record('episodes', $actorId, $fileId, $address);

        return $show;
    }

    /**
     * @throws CorrectionException
     */
    public function ignore(int $actorId, int $fileId, ?string $address): void
    {
        $this->corrections->ignore($fileId);
        $this->record('ignore', $actorId, $fileId, $address);
    }

    /**
     * @throws CorrectionException
     */
    public function recognizeAgain(int $actorId, int $fileId, ?string $address): void
    {
        $this->corrections->recognizeAgain($fileId);
        $this->record('recognize_again', $actorId, $fileId, $address);
    }

    private function record(string $action, int $actorId, int $fileId, ?string $address): void
    {
        $this->audit->record('catalog.corrected', $actorId, address: $address, context: ['action' => $action, 'file_id' => $fileId]);
    }
}
