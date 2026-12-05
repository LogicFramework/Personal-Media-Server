<?php

declare(strict_types=1);

namespace Modules\Library\Probe;

use Modules\Library\Process\ProcessException;

/**
 * Reads technical stream information from a media file (LIB-08).
 */
interface MediaProber
{
    /**
     * @param string $path Absolute path of the media file. It is only read.
     *
     * @throws ProbeException   when this file cannot be read as video: record it and continue.
     * @throws ProcessException when the prober itself cannot run: stop, the file is not to blame.
     */
    public function probe(string $path): MediaInfo;
}
