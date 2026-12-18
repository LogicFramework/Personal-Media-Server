<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Sync;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\TitleKind as CatalogKind;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Repositories\MetadataRepository;
use Modules\Metadata\Services\MetadataProvider;

/**
 * Keeps matched titles current without asking about each of them: TMDB lists the movies and
 * shows whose record changed on a day, and only those of them that are here are looked up
 * again. A corrected summary or a new season arrives in a day instead of after months, and
 * the periodic refresh stays as the net under it.
 */
class ChangeWatch
{
    /** TMDB answers for at most 14 days at once. */
    private const MAX_DAYS = 13;

    public function __construct(
        private readonly MetadataProvider $provider,
        private readonly CatalogMetadata $catalog,
        private readonly MetadataRepository $metadata,
    ) {
    }

    /**
     * Reads the change lists since they were read last (the first time: since yesterday).
     *
     * @return int how many titles will be looked up again
     *
     * @throws MetadataException when TMDB cannot be asked now; the day is read again next time
     */
    public function run(?DateTimeImmutable $now = null): int
    {
        $today  = ($now ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
        $marked = 0;

        foreach ([[TitleKind::Movie, CatalogKind::Movie], [TitleKind::Show, CatalogKind::Show]] as [$kind, $here]) {
            $last  = $this->metadata->changesCheckedOn($here->value);
            $since = $last === null ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $last, new DateTimeZone('UTC'));
            $since = $since instanceof DateTimeImmutable ? $since : $today->modify('-1 day');
            // The day read last is read again: it was not over then.
            $from = max($since, $today->modify('-' . self::MAX_DAYS . ' days'));

            $marked += $this->catalog->refreshRecords($here, $this->provider->changedIds($kind, $from->format('Y-m-d'), $today->format('Y-m-d')));
            $this->metadata->changesChecked($here->value, $today->format('Y-m-d'));
        }

        return $marked;
    }
}
