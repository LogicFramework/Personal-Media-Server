<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A title together with where it belongs.
 */
final readonly class TitleContext
{
    /**
     * @param Title $top     the movie or show it belongs to; itself for those
     * @param bool  $enabled false when its library is disabled, so that nothing plays from it
     */
    public function __construct(
        public Title $title,
        public Title $top,
        public bool $enabled,
    ) {
    }
}
