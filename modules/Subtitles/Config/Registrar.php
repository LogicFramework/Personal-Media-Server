<?php

declare(strict_types=1);

namespace Modules\Subtitles\Config;

use Modules\Subtitles\Jobs\DownloadSubtitleJob;
use Modules\Subtitles\Jobs\SearchSubtitlesJob;

/**
 * Adds the module's jobs to the queue's configuration.
 */
class Registrar
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function Jobs(): array
    {
        return ['handlers' => [
            SearchSubtitlesJob::TYPE   => SearchSubtitlesJob::class,
            DownloadSubtitleJob::TYPE  => DownloadSubtitleJob::class,
        ]];
    }
}
