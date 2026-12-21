<?php

declare(strict_types=1);

namespace Modules\Discovery\Config;

use Modules\Discovery\Jobs\BuildSuggestionsJob;
use Modules\Discovery\Jobs\ScheduleSuggestionsJob;

/**
 * Adds the module's jobs to the queue.
 */
class Registrar
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function Jobs(): array
    {
        return [
            'handlers' => [
                BuildSuggestionsJob::TYPE    => BuildSuggestionsJob::class,
                ScheduleSuggestionsJob::TYPE => ScheduleSuggestionsJob::class,
            ],
            'schedule' => [
                // A housekeeping job like the file checks.
                'suggestions' => ['type' => ScheduleSuggestionsJob::TYPE, 'everyMinutes' => 1440, 'priority' => -10],
            ],
        ];
    }
}
