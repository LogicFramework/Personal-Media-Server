<?php

declare(strict_types=1);

namespace Modules\Playback\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Config\Pms;
use Modules\Playback\Services\GrantService;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\FfprobeInspector;
use Modules\Playback\Services\Hls\HlsCache;
use Modules\Playback\Services\Hls\OrphanReaper;
use Modules\Playback\Services\Hls\StreamSupervisor;
use Modules\Playback\Services\Hls\SupervisorLock;
use Modules\Playback\Services\Hls\SystemProcessRunner;
use Modules\Playback\Services\MediaPathResolver;

class Services extends BaseService
{
    public static function grants(bool $getShared = true): GrantService
    {
        if ($getShared) {
            return static::getSharedInstance('grants');
        }

        $config = config(Pms::class);

        return new GrantService(
            Database::connect(),
            new MediaPathResolver($config->mediaRoots),
            $config->grantIdleSeconds,
            $config->grantLifetimeSeconds,
        );
    }

    public static function hlsCache(bool $getShared = true): HlsCache
    {
        if ($getShared) {
            return static::getSharedInstance('hlsCache');
        }

        return new HlsCache(config(Pms::class)->cachePath);
    }

    /** CLI only. */
    public static function supervisor(bool $getShared = true): StreamSupervisor
    {
        if ($getShared) {
            return static::getSharedInstance('supervisor');
        }

        $config = config(Pms::class);
        $cache  = static::hlsCache();

        return new StreamSupervisor(
            Database::connect(),
            new MediaPathResolver($config->mediaRoots),
            new FfprobeInspector($config->ffprobePath),
            new SystemProcessRunner($config->setprivPath),
            new FfmpegCommand($config->ffmpegPath, $config->readRate, $config->readRateBurstSeconds),
            $cache,
            $config->maxStreams,
            $config->streamIdleSeconds,
            $config->completedCacheSeconds,
            $config->grantIdleSeconds,
            $config->cacheLimitBytes,
            $config->cacheHardLimitBytes,
            $config->streamStallSeconds,
            new OrphanReaper($cache->basePath()),
        );
    }

    /** CLI only. */
    public static function supervisorLock(bool $getShared = true): SupervisorLock
    {
        if ($getShared) {
            return static::getSharedInstance('supervisorLock');
        }

        return new SupervisorLock(rtrim(config(Pms::class)->cachePath, '/') . '/stream-supervisor.lock');
    }
}
