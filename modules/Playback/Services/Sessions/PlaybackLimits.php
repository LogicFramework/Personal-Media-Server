<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Sessions;

use Config\Pms;

/**
 * The streaming limits in force: what an administrator saved on the Settings
 * page, otherwise Config\Pms (and so .env).
 */
final readonly class PlaybackLimits
{
    /** The Config\Pms properties an administrator may override. */
    public const NAMES = [
        'maxStreams', 'streamIdleSeconds', 'completedCacheSeconds', 'grantIdleSeconds',
        'grantLifetimeSeconds', 'cacheLimitBytes', 'cacheHardLimitBytes',
    ];

    public function __construct(
        public int $maxStreams,
        public int $streamIdleSeconds,
        public int $completedCacheSeconds,
        public int $grantIdleSeconds,
        public int $grantLifetimeSeconds,
        public int $cacheLimitBytes,
        public int $cacheHardLimitBytes,
    ) {
    }

    public static function current(): self
    {
        $values = [];

        foreach (self::NAMES as $name) {
            $values[$name] = (int) service('settings')->get(Pms::class . '.' . $name);
        }

        return new self(...$values);
    }
}
