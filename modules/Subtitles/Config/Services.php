<?php

declare(strict_types=1);

namespace Modules\Subtitles\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Config\Pms;
use Modules\Identity\Config\Identity;
use Modules\Playback\Services\Grants\MediaPathResolver;
use Modules\Subtitles\Http\CurlHttpClient;
use Modules\Subtitles\Http\HttpClient;
use Modules\Subtitles\Providers\CombinedProvider;
use Modules\Subtitles\Providers\ProviderRegistry;
use Modules\Subtitles\Providers\SubdlProvider;
use Modules\Subtitles\Providers\SubsRoProvider;
use Modules\Subtitles\Repositories\SubtitleSearchRepository;
use Modules\Subtitles\Services\SubtitleSearchService;
use Modules\Subtitles\Services\SubtitleStore;

class Services extends BaseService
{
    public static function subtitleSearchRepository(bool $getShared = true): SubtitleSearchRepository
    {
        if ($getShared) {
            return static::getSharedInstance('subtitleSearchRepository');
        }

        return new SubtitleSearchRepository(Database::connect());
    }

    /** Only the hosts of the providers below can ever be reached. */
    public static function subtitleHttp(bool $getShared = true): HttpClient
    {
        if ($getShared) {
            return static::getSharedInstance('subtitleHttp');
        }

        $config = config(Subtitles::class);

        return new CurlHttpClient(
            [SubdlProvider::API_HOST, SubdlProvider::DOWNLOAD_HOST, SubsRoProvider::API_HOST],
            $config->connectTimeoutSeconds,
            $config->timeoutSeconds,
        );
    }

    /** Add a provider here and its hosts above. */
    public static function subtitleProviders(bool $getShared = true): ProviderRegistry
    {
        if ($getShared) {
            return static::getSharedInstance('subtitleProviders');
        }

        $config = config(Subtitles::class);
        $http   = static::subtitleHttp();
        $subdl  = new SubdlProvider($http, $config);
        $subsro = new SubsRoProvider($http, $config);

        // The combined one asks all that are configured; a download goes to the provider named in the result.
        return new ProviderRegistry(new CombinedProvider($config->maxResults, $subdl, $subsro), $subdl, $subsro);
    }

    public static function subtitleStore(bool $getShared = true): SubtitleStore
    {
        if ($getShared) {
            return static::getSharedInstance('subtitleStore');
        }

        $pms = config(Pms::class);

        return new SubtitleStore(
            $pms->subtitleStore(),
            (new MediaPathResolver($pms->mediaRoots))->rootPaths(),
            config(Subtitles::class)->maxSubtitleBytes,
        );
    }

    public static function subtitleSearch(bool $getShared = true): SubtitleSearchService
    {
        if ($getShared) {
            return static::getSharedInstance('subtitleSearch');
        }

        return new SubtitleSearchService(
            static::subtitleSearchRepository(),
            service('playableFiles'),
            service('catalog'),
            service('jobQueue'),
            static::subtitleProviders(),
            config(Subtitles::class),
            config(Identity::class),
        );
    }
}
