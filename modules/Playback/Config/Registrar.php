<?php

declare(strict_types=1);

namespace Modules\Playback\Config;

use Modules\Playback\Jobs\ConvertSubtitleJob;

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
        return ['handlers' => [ConvertSubtitleJob::TYPE => ConvertSubtitleJob::class]];
    }
}
