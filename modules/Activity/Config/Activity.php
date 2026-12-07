<?php

declare(strict_types=1);

namespace Modules\Activity\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Watch state thresholds (REQUIREMENTS §3.3). Set them in .env as
 * activity.recordAfterSeconds and so on.
 */
class Activity extends BaseConfig
{
    /** Progress is recorded from this position on. */
    public int $recordAfterSeconds = 60;

    /** A title is watched from this share of its duration on (1 to 100). */
    public int $watchedPercent = 90;

    /** Reports closer together than this belong to one entry of the watch history. */
    public int $historyGapMinutes = 30;
}
