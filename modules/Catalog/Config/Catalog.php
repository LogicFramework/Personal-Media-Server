<?php

declare(strict_types=1);

namespace Modules\Catalog\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Catalog settings. Other modules fill in the seams through their Registrar.
 */
class Catalog extends BaseConfig
{
    /** Class implementing Modules\Catalog\Services\Artwork; empty for none. */
    public string $artwork = '';

    /** Class implementing Modules\Catalog\Services\EpisodeStills; empty for none. */
    public string $episodeStills = '';
}
