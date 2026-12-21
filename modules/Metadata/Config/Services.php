<?php

declare(strict_types=1);

namespace Modules\Metadata\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Config\Encryption;
use Config\Pms;
use Config\Services as AppServices;
use Modules\Metadata\Repositories\FactsRepository;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Metadata\Repositories\MetadataRepository;
use Modules\Metadata\Services\Artwork\ArtworkAccess;
use Modules\Metadata\Services\Artwork\ArtworkSignature;
use Modules\Metadata\Services\Artwork\ArtworkStore;
use Modules\Metadata\Services\Artwork\ArtworkSync;
use Modules\Metadata\Services\Artwork\CandidatePosters;
use Modules\Metadata\Services\Artwork\ImageDownloader;
use Modules\Metadata\Services\BoundedCurlRequest;
use Modules\Metadata\Services\Matching\MatchScorer;
use Modules\Metadata\Services\Matching\TitleMatcher;
use Modules\Metadata\Services\MetadataProvider;
use Modules\Metadata\Services\Review\ReviewQueue;
use Modules\Metadata\Services\Review\TitleCorrections;
use Modules\Metadata\Services\Review\TitleReview;
use Modules\Metadata\Services\Sync\ExpectedEpisodesSync;
use Modules\Metadata\Services\Sync\MetadataRetention;
use Modules\Metadata\Services\Sync\CandidateLookup;
use Modules\Metadata\Services\Sync\ChangeWatch;
use Modules\Metadata\Services\Sync\MetadataSync;
use Modules\Metadata\Services\Sync\PersonLookup;
use Modules\Metadata\Services\CandidateFacts;
use Modules\Metadata\Services\TitleFacts;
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
        $client = new TmdbClient(BoundedCurlRequest::create($config->maxResponseBytes), $config, AppServices::logger());

        return new TmdbProvider($client, $config);
    }

    /** For a person who waits at a page: one try, and not for long. */
    public static function metadataSearch(bool $getShared = true): MetadataProvider
    {
        if ($getShared) {
            return static::getSharedInstance('metadataSearch');
        }

        /** @var Metadata $config */
        $config                       = clone config(Metadata::class);
        $config->maxAttempts          = 1;
        $config->connectTimeoutSeconds = 4.0;
        $config->timeoutSeconds       = 8.0;
        $client                       = new TmdbClient(BoundedCurlRequest::create($config->maxResponseBytes), $config, AppServices::logger());

        return new TmdbProvider($client, $config);
    }

    public static function titleFacts(bool $getShared = true): TitleFacts
    {
        if ($getShared) {
            return static::getSharedInstance('titleFacts');
        }

        return new TitleFacts(
            service('catalogMetadata'),
            new FactsRepository(Database::connect()),
            new ImageRepository(Database::connect()),
            substr(config(Metadata::class)->language, 0, 2),
        );
    }

    public static function titleCorrections(bool $getShared = true): TitleCorrections
    {
        if ($getShared) {
            return static::getSharedInstance('titleCorrections');
        }

        return new TitleCorrections(
            service('catalogCorrection'),
            static::metadataSearch(),
            static::metadataRepository(),
            new ImageRepository(Database::connect()),
            static::artworkStore(),
        );
    }

    public static function titleReview(bool $getShared = true): TitleReview
    {
        if ($getShared) {
            return static::getSharedInstance('titleReview');
        }

        return new TitleReview(
            service('catalog'),
            service('catalogBrowser'),
            service('catalogCorrection'),
            static::titleCorrections(),
            service('catalogMetadata'),
            service('auditLog'),
            config(Metadata::class),
        );
    }

    public static function metadataRepository(bool $getShared = true): MetadataRepository
    {
        if ($getShared) {
            return static::getSharedInstance('metadataRepository');
        }

        return new MetadataRepository(Database::connect());
    }

    public static function metadataSync(bool $getShared = true): MetadataSync
    {
        if ($getShared) {
            return static::getSharedInstance('metadataSync');
        }

        return new MetadataSync(
            service('catalogMetadata'),
            static::titleMatcher(),
            static::metadataProvider(),
            static::metadataRepository(),
            new ImageRepository(Database::connect()),
            AppServices::logger(),
            config(Metadata::class)->refreshAfterDays,
            config(Metadata::class)->translationLocales(),
        );
    }

    public static function personLookup(bool $getShared = true): PersonLookup
    {
        if ($getShared) {
            return static::getSharedInstance('personLookup');
        }

        /** @var Metadata $config */
        $config = config(Metadata::class);

        return new PersonLookup(
            static::metadataProvider(),
            static::metadataRepository(),
            new ImageRepository(Database::connect()),
            service('jobQueue'),
            AppServices::logger(),
            $config->refreshAfterDays,
            $config->token() !== '',
        );
    }

    public static function candidateLookup(bool $getShared = true): CandidateLookup
    {
        if ($getShared) {
            return static::getSharedInstance('candidateLookup');
        }

        /** @var Metadata $config */
        $config = config(Metadata::class);

        return new CandidateLookup(
            static::metadataProvider(),
            static::metadataRepository(),
            service('jobQueue'),
            AppServices::logger(),
            $config->refreshAfterDays,
            $config->token() !== '',
        );
    }

    public static function candidateFacts(bool $getShared = true): CandidateFacts
    {
        if ($getShared) {
            return static::getSharedInstance('candidateFacts');
        }

        /** @var Metadata $config */
        $config = config(Metadata::class);

        return new CandidateFacts(static::metadataRepository(), $config->refreshAfterDays, $config->expireAfterDays);
    }

    public static function changeWatch(bool $getShared = true): ChangeWatch
    {
        if ($getShared) {
            return static::getSharedInstance('changeWatch');
        }

        return new ChangeWatch(static::metadataProvider(), service('catalogMetadata'), static::metadataRepository());
    }

    public static function expectedEpisodesSync(bool $getShared = true): ExpectedEpisodesSync
    {
        if ($getShared) {
            return static::getSharedInstance('expectedEpisodesSync');
        }

        return new ExpectedEpisodesSync(service('expectedEpisodes'), static::metadataProvider(), AppServices::logger());
    }

    public static function metadataRetention(bool $getShared = true): MetadataRetention
    {
        if ($getShared) {
            return static::getSharedInstance('metadataRetention');
        }

        /** @var Metadata $config */
        $config = config(Metadata::class);

        return new MetadataRetention(
            service('catalogMetadata'),
            static::metadataRepository(),
            new ImageRepository(Database::connect()),
            static::artworkStore(),
            AppServices::logger(),
            $config->refreshAfterDays,
            $config->expireAfterDays,
        );
    }

    /** Null without a cache directory: there is nowhere to keep pictures. */
    public static function artworkStore(bool $getShared = true): ?ArtworkStore
    {
        if ($getShared) {
            return static::getSharedInstance('artworkStore');
        }

        /** @var Pms $pms */
        $pms = config(Pms::class);

        return $pms->cachePath === '' ? null : new ArtworkStore($pms->cachePath);
    }

    public static function artworkAccess(bool $getShared = true): ArtworkAccess
    {
        if ($getShared) {
            return static::getSharedInstance('artworkAccess');
        }

        return new ArtworkAccess();
    }

    public static function artworkSignature(bool $getShared = true): ArtworkSignature
    {
        if ($getShared) {
            return static::getSharedInstance('artworkSignature');
        }

        return new ArtworkSignature(config(Encryption::class)->key);
    }

    public static function artworkSync(bool $getShared = true): ?ArtworkSync
    {
        if ($getShared) {
            return static::getSharedInstance('artworkSync');
        }

        $store = static::artworkStore();

        if ($store === null) {
            return null;
        }

        /** @var Metadata $config */
        $config = config(Metadata::class);

        return new ArtworkSync(
            new ImageRepository(Database::connect()),
            $store,
            new ImageDownloader(BoundedCurlRequest::create($config->maxImageBytes), $config),
            static::metadataProvider(),
            AppServices::logger(),
            $config->refreshAfterDays,
        );
    }

    /** Small covers for the correction page, kept in the cache folder. */
    public static function candidatePosters(bool $getShared = true): CandidatePosters
    {
        if ($getShared) {
            return static::getSharedInstance('candidatePosters');
        }

        /** @var Metadata $config */
        $config = config(Metadata::class);

        return new CandidatePosters(
            new ImageDownloader(BoundedCurlRequest::create($config->maxImageBytes), $config),
            $config,
            WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'tmdb-posters',
        );
    }

    public static function reviewQueue(bool $getShared = true): ReviewQueue
    {
        if ($getShared) {
            return static::getSharedInstance('reviewQueue');
        }

        return new ReviewQueue(service('catalogMetadata'), static::metadataRepository());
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
