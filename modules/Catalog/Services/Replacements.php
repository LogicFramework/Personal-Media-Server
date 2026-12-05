<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use CodeIgniter\Events\Events;
use Modules\Catalog\Events\TitlesReplaced;
use Modules\Catalog\Repositories\TitleRepository;

/**
 * Tells which titles took over from those that lost their last file, whether a
 * scan or a person moved it, so that what is attached to them moves too (LIB-07).
 * Called inside the transaction that changed the links.
 */
final class Replacements
{
    /**
     * As many new as left titles pair up in viewing order; otherwise every new
     * title takes over from every left one.
     *
     * @param list<int> $earlier the titles that were played before
     * @param list<int> $targets the titles that are played now, in viewing order
     */
    public static function announce(TitleRepository $titles, array $earlier, array $targets): void
    {
        $added = array_values(array_diff($targets, $earlier));
        $left  = array_values(array_filter(
            array_diff($earlier, $targets),
            static fn (int $id): bool => $titles->countFiles($id) === 0,
        ));

        if ($added === [] || $left === []) {
            return;
        }

        $order = [];

        foreach ($left as $id) {
            $title      = $titles->find($id);
            $order[$id] = [$title?->seasonNumber, $title?->episodeNumber, $id];
        }

        usort($left, static fn (int $a, int $b): int => $order[$a] <=> $order[$b]);
        $replacements = [];

        foreach ($left as $index => $id) {
            $replacements[$id] = count($left) === count($added) ? [$added[$index]] : $added;
        }

        Events::trigger(TitlesReplaced::EVENT, new TitlesReplaced($replacements));
    }
}
