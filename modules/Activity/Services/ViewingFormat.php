<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleContext;
use Modules\Catalog\Services\TitleFile;

/**
 * How the viewing services describe titles and times, and which file of a title they offer.
 */
final class ViewingFormat
{
    /**
     * The file to play: the one last played while it is there, otherwise the first.
     *
     * @param list<TitleFile> $files
     */
    public static function preferred(array $files, ?int $fileId): ?TitleFile
    {
        foreach ($files as $file) {
            if ($file->file->id === $fileId) {
                return $file;
            }
        }

        return $files[0] ?? null;
    }

    /** @return array<string, mixed> */
    public static function describeContext(TitleContext $context): array
    {
        return ViewingFormat::describe($context->title, $context->title->id === $context->top->id ? null : $context->top);
    }

    /** @return array<string, mixed> */
    public static function describe(Title $title, ?Title $show): array
    {
        return [
            'id'             => $title->id,
            'kind'           => $title->kind->value,
            'name'           => $title->name,
            'year'           => $title->year,
            'season_number'  => $title->seasonNumber,
            'episode_number' => $title->episodeNumber,
            'show'           => $show === null ? null : ['id' => $show->id, 'name' => $show->name, 'year' => $show->year],
        ];
    }

    public static function iso(DateTimeInterface $at): string
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
