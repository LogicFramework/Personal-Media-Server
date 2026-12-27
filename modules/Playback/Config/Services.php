<?php

declare(strict_types=1);

namespace Modules\Playback\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Config\Pms;
use Modules\Library\Support\MediaRoots;
use Modules\Playback\Services\Cast\CastMetadata;
use Modules\Playback\Services\Cast\CastSupport;
use Modules\Playback\Services\Decision\PlaybackDecisionEngine;
use Modules\Playback\Services\Grants\GrantService;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\FfprobeInspector;
use Modules\Playback\Services\Hls\HlsCache;
use Modules\Playback\Services\Hls\OrphanReaper;
use Modules\Playback\Services\Hls\RemuxProbe;
use Modules\Playback\Services\Hls\StreamSupervisor;
use Modules\Playback\Services\Hls\SupervisorLock;
use Modules\Playback\Services\Hls\SystemProcessLauncher;
use Modules\Playback\Services\Captions\ImageSubtitles;
use Modules\Playback\Services\Decision\MediaInfoMapper;
use Modules\Playback\Services\Cast\PlaybackDiagnosis;
use Modules\Playback\Services\Grants\MediaPathResolver;
use Modules\Playback\Services\Sessions\PlaybackAccess;
use Modules\Playback\Services\Sessions\PlaybackLimits;
use Modules\Playback\Services\Sessions\PlaybackService;
use Modules\Playback\Services\Cast\PlayerCover;
use Modules\Playback\Services\Remote\RemotePlayers;
use Modules\Playback\Services\Sessions\StreamMonitor;
use Modules\Playback\Services\Captions\SubtitleCache;
use Modules\Playback\Services\Thumbnails\EpisodeFrames;
use Modules\Playback\Services\Thumbnails\MediaThumbnails;
use Modules\Playback\Services\Remote\WatchParties;

class Services extends BaseService
{
    public static function grants(bool $getShared = true): GrantService
    {
        if ($getShared) {
            return static::getSharedInstance('grants');
        }

        $limits = PlaybackLimits::current();

        return new GrantService(
            Database::connect(),
            new MediaPathResolver(config(Pms::class)->mediaRoots),
            $limits->grantIdleSeconds,
            $limits->grantLifetimeSeconds,
            static::playbackAccess(),
            service('auditLog'),
        );
    }

    public static function playbackAccess(bool $getShared = true): PlaybackAccess
    {
        if ($getShared) {
            return static::getSharedInstance('playbackAccess');
        }

        return new PlaybackAccess(service('playableFiles'), service('profiles'));
    }

    public static function playerCover(bool $getShared = true): PlayerCover
    {
        if ($getShared) {
            return static::getSharedInstance('playerCover');
        }

        return new PlayerCover(service('catalog'), service('titleArtwork'));
    }

    public static function castSupport(bool $getShared = true): CastSupport
    {
        if ($getShared) {
            return static::getSharedInstance('castSupport');
        }

        return new CastSupport();
    }

    public static function castMetadata(bool $getShared = true): CastMetadata
    {
        if ($getShared) {
            return static::getSharedInstance('castMetadata');
        }

        return new CastMetadata(service('viewing'), service('catalog'), service('titleArtwork'));
    }

    public static function subtitleCache(bool $getShared = true): SubtitleCache
    {
        if ($getShared) {
            return static::getSharedInstance('subtitleCache');
        }

        return new SubtitleCache(service('mediaDetails'), service('jobQueue'), config(Pms::class)->cachePath);
    }

    public static function playback(bool $getShared = true): PlaybackService
    {
        if ($getShared) {
            return static::getSharedInstance('playback');
        }

        $config = config(Pms::class);
        $limits = PlaybackLimits::current();

        return new PlaybackService(
            static::grants(),
            static::playbackAccess(),
            service('playableFiles'),
            service('mediaDetails'),
            new MediaInfoMapper(),
            new PlaybackDecisionEngine(),
            static::subtitleCache(),
            new MediaPathResolver($config->mediaRoots),
            service('auditLog'),
            $limits->maxStreams,
            $limits->streamIdleSeconds,
            config(Streams::class)->perAccount($limits->maxStreams),
            static::castSupport(),
            static::castMetadata(),
            service('members'),
            service('mediaMarkers'),
            static::mediaThumbnails(),
        );
    }

    public static function episodeFrames(bool $getShared = true): EpisodeFrames
    {
        if ($getShared) {
            return static::getSharedInstance('episodeFrames');
        }

        /** @var Pms $config */
        $config = config(Pms::class);

        return new EpisodeFrames(Database::connect(), service('processRunner'), new MediaRoots($config->mediaRoots), $config->ffmpegPath, $config->cachePath, service('catalogMetadata'), service('episodeStills'));
    }

    public static function mediaThumbnails(bool $getShared = true): MediaThumbnails
    {
        if ($getShared) {
            return static::getSharedInstance('mediaThumbnails');
        }

        $config = config(Pms::class);

        return new MediaThumbnails(Database::connect(), service('processRunner'), new MediaRoots($config->mediaRoots), $config->ffmpegPath, $config->cachePath);
    }

    public static function remotePlayers(bool $getShared = true): RemotePlayers
    {
        if ($getShared) {
            return static::getSharedInstance('remotePlayers');
        }

        return new RemotePlayers(Database::connect(), service('playableFiles'));
    }

    public static function watchParties(bool $getShared = true): WatchParties
    {
        if ($getShared) {
            return static::getSharedInstance('watchParties');
        }

        return new WatchParties(Database::connect(), service('playableFiles'));
    }

    public static function streamMonitor(bool $getShared = true): StreamMonitor
    {
        if ($getShared) {
            return static::getSharedInstance('streamMonitor');
        }

        return new StreamMonitor(Database::connect(), static::grants(), service('auditLog'), PlaybackLimits::current());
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

        // Starts from the server configuration: building it must not need the
        // database. The command applies saved limits once it can read them.
        $config = config(Pms::class);
        $cache  = static::hlsCache();

        return new StreamSupervisor(
            Database::connect(),
            new MediaPathResolver($config->mediaRoots),
            new FfprobeInspector($config->ffprobePath),
            new SystemProcessLauncher($config->setprivPath),
            static::ffmpegCommand(),
            $cache,
            $config->maxStreams,
            $config->streamIdleSeconds,
            $config->completedCacheSeconds,
            $config->grantIdleSeconds,
            $config->cacheLimitBytes,
            $config->cacheHardLimitBytes,
            $config->streamStallSeconds,
            new OrphanReaper($cache->basePath()),
            new ImageSubtitles(service('mediaDetails'), new MediaPathResolver($config->mediaRoots)),
        );
    }

    public static function ffmpegCommand(bool $getShared = true): FfmpegCommand
    {
        if ($getShared) {
            return static::getSharedInstance('ffmpegCommand');
        }

        $config = config(Pms::class);

        return new FfmpegCommand(
            $config->ffmpegPath,
            $config->readRate,
            $config->readRateBurstSeconds,
            $config->videoAccelDevice,
            $config->videoThreads,
        );
    }

    public static function playbackDiagnosis(bool $getShared = true): PlaybackDiagnosis
    {
        if ($getShared) {
            return static::getSharedInstance('playbackDiagnosis');
        }

        return new PlaybackDiagnosis(service('playableFiles'), service('mediaDetails'), new MediaInfoMapper(), new PlaybackDecisionEngine());
    }

    /** CLI only. */
    public static function remuxProbe(): RemuxProbe
    {
        $config = config(Pms::class);

        return new RemuxProbe(
            new FfprobeInspector($config->ffprobePath),
            static::ffmpegCommand(),
            new SystemProcessLauncher($config->setprivPath),
            // Beside the stream cache, not in it: the supervisor removes every folder there that no session owns.
            new HlsCache(rtrim($config->cachePath, '/') . '/probe'),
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
