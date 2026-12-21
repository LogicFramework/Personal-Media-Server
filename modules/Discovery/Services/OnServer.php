<?php

declare(strict_types=1);

namespace Modules\Discovery\Services;

use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * Which records the account has on the server: a matched movie or show it may see and that is
 * listed (it has a file). A title in a library the account may not see counts as absent.
 */
class OnServer
{
    public function __construct(
        private readonly CatalogMetadata $records,
        private readonly CatalogBrowser $browser,
    ) {
    }

    /**
     * @param list<string> $keys "movie:603"
     *
     * @return array<string, Title> the account's title of each key that it has, keyed like the input
     */
    public function titles(Actor $actor, array $keys): array
    {
        $byKind = [];

        foreach ($keys as $key) {
            [$kind, $id]       = SuggestionBuilder::split($key);
            $byKind[$kind][] = $id;
        }

        $found = [];

        foreach ($byKind as $kind => $ids) {
            $kind   = TitleKind::from($kind);
            $titles = $this->records->titlesOfRecords($kind, $ids);

            if ($titles === []) {
                continue;
            }

            foreach ($this->browser->first($actor, new BrowseQuery([$kind], onlyIds: $titles), count($titles)) as $title) {
                if ($title->tmdbId !== null) {
                    $found[$kind->value . ':' . $title->tmdbId] ??= $title;
                }
            }
        }

        return $found;
    }
}
