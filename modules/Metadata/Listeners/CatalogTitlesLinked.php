<?php

declare(strict_types=1);

namespace Modules\Metadata\Listeners;

use Modules\Catalog\Events\TitlesLinked;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Jobs\FetchRequest;

/**
 * Answers "catalog_titles_linked" by queuing a lookup, if TMDB is configured.
 */
final class CatalogTitlesLinked
{
    public static function handle(TitlesLinked $event): void
    {
        /** @var Metadata $config */
        $config = config(Metadata::class);

        if ($config->tmdbToken !== '') {
            FetchRequest::push();
        }
    }
}
