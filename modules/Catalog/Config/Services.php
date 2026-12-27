<?php

declare(strict_types=1);

namespace Modules\Catalog\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Modules\Catalog\Config\Catalog as CatalogConfig;
use Modules\Catalog\Repositories\BrowseRepository;
use Modules\Catalog\Repositories\CollectionRepository;
use Modules\Catalog\Repositories\ExpectedEpisodeRepository;
use Modules\Catalog\Repositories\TitleMetadataRepository;
use Modules\Catalog\Repositories\TitleRepository;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\CatalogCollections;
use Modules\Catalog\Services\CatalogCorrection;
use Modules\Catalog\Services\CatalogLinker;
use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\EpisodeStills;
use Modules\Catalog\Services\ExpectedEpisodes;
use Modules\Catalog\Services\FileCorrections;
use Modules\Catalog\Services\NoArtwork;
use Modules\Catalog\Services\NoEpisodeStills;
use Modules\Catalog\Services\VisibleScope;

class Services extends BaseService
{
    public static function catalog(bool $getShared = true): Catalog
    {
        if ($getShared) {
            return static::getSharedInstance('catalog');
        }

        return new Catalog(new TitleRepository(Database::connect()), service('libraryAccess'), service('fileMatching'), service('visibleScope'));
    }

    public static function visibleScope(bool $getShared = true): VisibleScope
    {
        if ($getShared) {
            return static::getSharedInstance('visibleScope');
        }

        return new VisibleScope(service('libraryAccess'), new TitleRepository(Database::connect()));
    }

    public static function catalogBrowser(bool $getShared = true): CatalogBrowser
    {
        if ($getShared) {
            return static::getSharedInstance('catalogBrowser');
        }

        return new CatalogBrowser(new BrowseRepository(Database::connect()), service('libraryAccess'), service('visibleScope'));
    }

    public static function catalogCollections(bool $getShared = true): CatalogCollections
    {
        if ($getShared) {
            return static::getSharedInstance('catalogCollections');
        }

        return new CatalogCollections(new CollectionRepository(Database::connect()), service('visibleScope'));
    }

    public static function catalogCorrection(bool $getShared = true): CatalogCorrection
    {
        if ($getShared) {
            return static::getSharedInstance('catalogCorrection');
        }

        $db = Database::connect();

        return new CatalogCorrection(new TitleRepository($db), new TitleMetadataRepository($db), service('fileMatching'));
    }

    public static function fileCorrections(bool $getShared = true): FileCorrections
    {
        if ($getShared) {
            return static::getSharedInstance('fileCorrections');
        }

        return new FileCorrections(static::catalogCorrection(), service('auditLog'));
    }

    public static function catalogLinker(bool $getShared = true): CatalogLinker
    {
        if ($getShared) {
            return static::getSharedInstance('catalogLinker');
        }

        $db = Database::connect();

        return new CatalogLinker(new TitleRepository($db), service('fileMatching'), new TitleMetadataRepository($db));
    }

    public static function catalogMetadata(bool $getShared = true): CatalogMetadata
    {
        if ($getShared) {
            return static::getSharedInstance('catalogMetadata');
        }

        $db = Database::connect();

        return new CatalogMetadata(new TitleMetadataRepository($db), new CollectionRepository($db));
    }

    public static function expectedEpisodes(bool $getShared = true): ExpectedEpisodes
    {
        if ($getShared) {
            return static::getSharedInstance('expectedEpisodes');
        }

        return new ExpectedEpisodes(new ExpectedEpisodeRepository(Database::connect()));
    }

    public static function titleArtwork(bool $getShared = true): Artwork
    {
        if ($getShared) {
            return static::getSharedInstance('titleArtwork');
        }

        /** @var CatalogConfig $config */
        $config = config(CatalogConfig::class);
        $class  = $config->artwork;

        return is_subclass_of($class, Artwork::class) ? new $class() : new NoArtwork();
    }

    public static function episodeStills(bool $getShared = true): EpisodeStills
    {
        if ($getShared) {
            return static::getSharedInstance('episodeStills');
        }

        /** @var CatalogConfig $config */
        $config = config(CatalogConfig::class);
        $class  = $config->episodeStills;

        return is_subclass_of($class, EpisodeStills::class) ? new $class() : new NoEpisodeStills();
    }
}
