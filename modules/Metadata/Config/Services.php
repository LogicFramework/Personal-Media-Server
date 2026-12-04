<?php

declare(strict_types=1);

namespace Modules\Metadata\Config;

use CodeIgniter\Config\BaseService;
use Config\Services as AppServices;
use Modules\Metadata\Services\Matching\MatchScorer;
use Modules\Metadata\Services\Matching\TitleMatcher;
use Modules\Metadata\Services\MetadataProvider;
use Modules\Metadata\Services\Tmdb\TmdbClient;
use Modules\Metadata\Services\Tmdb\TmdbProvider;

class Services extends BaseService
{
    public static function metadataProvider(bool $getShared = true): MetadataProvider
    {
        if ($getShared) {
            return static::getSharedInstance('metadataProvider');
        }

        /** @var Metadata $config */
        $config = config(Metadata::class);
        $client = new TmdbClient(AppServices::curlrequest(getShared: false), $config, AppServices::logger());

        return new TmdbProvider($client, $config);
    }

    public static function titleMatcher(bool $getShared = true): TitleMatcher
    {
        if ($getShared) {
            return static::getSharedInstance('titleMatcher');
        }

        /** @var Metadata $config */
        $config = config(Metadata::class);

        return new TitleMatcher(
            static::metadataProvider(),
            new MatchScorer($config->autoMatchScore, $config->autoMatchMargin),
        );
    }
}
