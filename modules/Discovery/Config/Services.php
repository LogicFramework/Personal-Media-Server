<?php

declare(strict_types=1);

namespace Modules\Discovery\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Modules\Discovery\Repositories\SuggestionRepository;
use Modules\Discovery\Services\AgeGate;
use Modules\Discovery\Services\OnServer;
use Modules\Discovery\Services\SuggestionBuilder;
use Modules\Discovery\Services\SuggestionPages;
use Modules\Discovery\Services\SuggestionRuns;
use Modules\Discovery\Services\Suggestions;

class Services extends BaseService
{
    public static function suggestionBuilder(bool $getShared = true): SuggestionBuilder
    {
        if ($getShared) {
            return static::getSharedInstance('suggestionBuilder');
        }

        return new SuggestionBuilder(
            config(Discovery::class),
            service('tasteMarks'),
            service('stateOverview'),
            service('catalog'),
            service('catalogBrowser'),
            service('catalogCollections'),
            new OnServer(service('catalogMetadata'), service('catalogBrowser')),
            service('titleFacts'),
            service('candidateFacts'),
            new SuggestionRepository(Database::connect()),
            self::ageGate(),
        );
    }

    public static function suggestionRuns(bool $getShared = true): SuggestionRuns
    {
        if ($getShared) {
            return static::getSharedInstance('suggestionRuns');
        }

        return new SuggestionRuns(
            config(Discovery::class),
            static::suggestionBuilder(),
            new SuggestionRepository(Database::connect()),
            service('tasteMarks'),
            service('stateOverview'),
            new OnServer(service('catalogMetadata'), service('catalogBrowser')),
            service('personLookup'),
            service('candidateLookup'),
            service('jobQueue'),
        );
    }

    public static function suggestionPages(bool $getShared = true): SuggestionPages
    {
        if ($getShared) {
            return static::getSharedInstance('suggestionPages');
        }

        return new SuggestionPages(
            static::suggestions(),
            static::suggestionRuns(),
            service('tasteMarks'),
            new OnServer(service('catalogMetadata'), service('catalogBrowser')),
            service('candidateFacts'),
            service('candidatePosters'),
            self::ageGate(),
        );
    }

    public static function suggestions(bool $getShared = true): Suggestions
    {
        if ($getShared) {
            return static::getSharedInstance('suggestions');
        }

        return new Suggestions(
            new SuggestionRepository(Database::connect()),
            service('tasteMarks'),
            new OnServer(service('catalogMetadata'), service('catalogBrowser')),
            service('candidateFacts'),
            self::ageGate(),
        );
    }

    private static function ageGate(): AgeGate
    {
        return new AgeGate(service('libraryAccess'), service('candidateFacts'), service('catalogMetadata'));
    }
}
