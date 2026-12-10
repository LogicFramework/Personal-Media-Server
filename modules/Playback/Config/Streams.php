<?php

declare(strict_types=1);

namespace Modules\Playback\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Settings of playback sessions. Override in .env as `streams.<property>`.
 */
class Streams extends BaseConfig
{
    /**
     * Converted streams one account may have at a time. 0 leaves one of the
     * server's slots (pms.maxStreams) to other accounts, but never means less
     * than two (a household often shares one account).
     */
    public int $maxStreamsPerAccount = 0;

    /** Days an ended or expired session is kept before it is deleted. */
    public int $keepEndedDays = 3;

    public function perAccount(int $serverLimit): int
    {
        return $this->maxStreamsPerAccount > 0 ? $this->maxStreamsPerAccount : max(2, $serverLimit - 1);
    }
}
