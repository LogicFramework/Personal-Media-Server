<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/** A local picture as Nginx delivers it. */
final readonly class ArtworkFile
{
    public function __construct(
        public string $accelUri,
        public string $contentType,
    ) {
    }
}
