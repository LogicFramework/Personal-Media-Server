<?php

declare(strict_types=1);

namespace Modules\Browse\Config;

use CodeIgniter\Config\BaseService;
use Modules\Browse\Services\ApiPresenter;
use Modules\Browse\Services\Calendar;
use Modules\Browse\Services\CollectionCards;
use Modules\Browse\Services\CollectionPages;
use Modules\Browse\Services\Cards;
use Modules\Browse\Services\HomeContent;
use Modules\Browse\Services\PersonPages;
use Modules\Browse\Services\SearchResults;
use Modules\Browse\Services\TitleDocuments;
use Modules\Browse\Services\TitleList;
use Modules\Browse\Services\TitlePages;
use Modules\Browse\Services\ViewingStatistics;

class Services extends BaseService
{
    public static function apiPresenter(bool $getShared = true): ApiPresenter
    {
        if ($getShared) {
            return static::getSharedInstance('apiPresenter');
        }

        return new ApiPresenter(service('titleArtwork'));
    }

    public static function titleCards(bool $getShared = true): Cards
    {
        if ($getShared) {
            return static::getSharedInstance('titleCards');
        }

        return new Cards(service('catalog'), service('titleArtwork'), service('stateOverview'), service('viewing'), service('fileMatching'));
    }

    public static function collectionCards(bool $getShared = true): CollectionCards
    {
        if ($getShared) {
            return static::getSharedInstance('collectionCards');
        }

        return new CollectionCards(service('titleArtwork'), service('stateOverview'));
    }

    public static function collectionPages(bool $getShared = true): CollectionPages
    {
        if ($getShared) {
            return static::getSharedInstance('collectionPages');
        }

        return new CollectionPages(service('catalogCollections'), service('titleCards'), service('collectionCards'), service('titleArtwork'));
    }

    public static function titleList(bool $getShared = true): TitleList
    {
        if ($getShared) {
            return static::getSharedInstance('titleList');
        }

        return new TitleList(service('catalogBrowser'), service('catalog'), service('stateOverview'), service('titleFacts'));
    }

    public static function homeContent(bool $getShared = true): HomeContent
    {
        if ($getShared) {
            return static::getSharedInstance('homeContent');
        }

        return new HomeContent(service('catalogBrowser'), service('catalog'), service('titleArtwork'), service('viewing'), service('continueList'), service('nextUp'), service('titleCards'), service('titleFacts'), service('stateOverview'), service('expectedEpisodes'), service('suggestionPages'));
    }

    public static function calendar(bool $getShared = true): Calendar
    {
        if ($getShared) {
            return static::getSharedInstance('calendar');
        }

        return new Calendar(service('expectedEpisodes'), service('catalogBrowser'), service('titleArtwork'), service('stateOverview'));
    }

    public static function titlePages(bool $getShared = true): TitlePages
    {
        if ($getShared) {
            return static::getSharedInstance('titlePages');
        }

        return new TitlePages(
            service('catalog'),
            service('titleArtwork'),
            service('titleFacts'),
            service('viewing'),
            service('nextUp'),
            service('fileMatching'),
            service('catalogCollections'),
            service('expectedEpisodes'),
            service('catalogBrowser'),
            service('titleCards'),
            service('profileLists'),
            service('tasteMarks'),
        );
    }

    public static function viewingStatistics(bool $getShared = true): ViewingStatistics
    {
        if ($getShared) {
            return static::getSharedInstance('viewingStatistics');
        }

        return new ViewingStatistics(service('watchHistory'), service('catalog'), service('titleFacts'));
    }

    public static function personPages(bool $getShared = true): PersonPages
    {
        if ($getShared) {
            return static::getSharedInstance('personPages');
        }

        return new PersonPages(service('titleFacts'), service('catalogBrowser'), service('titleCards'), service('personLookup'), service('candidatePosters'), service('tasteMarks'));
    }

    public static function titleDocuments(bool $getShared = true): TitleDocuments
    {
        if ($getShared) {
            return static::getSharedInstance('titleDocuments');
        }

        return new TitleDocuments(
            service('catalog'),
            service('titlePages'),
            service('viewing'),
            service('profileLists'),
            service('mediaDetails'),
            service('titleArtwork'),
            service('apiPresenter'),
        );
    }

    public static function searchResults(bool $getShared = true): SearchResults
    {
        if ($getShared) {
            return static::getSharedInstance('searchResults');
        }

        return new SearchResults(service('catalogBrowser'), service('catalog'), service('titleFacts'), service('titleCards'), service('catalogCollections'), service('collectionCards'), service('throttler'));
    }
}
