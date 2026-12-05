<?php

declare(strict_types=1);

namespace Modules\Catalog\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Modules\Catalog\Repositories\TitleRepository;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogLinker;

class Services extends BaseService
{
    public static function catalog(bool $getShared = true): Catalog
    {
        if ($getShared) {
            return static::getSharedInstance('catalog');
        }

        return new Catalog(new TitleRepository(Database::connect()), service('libraryAccess'), service('fileMatching'));
    }

    public static function catalogLinker(bool $getShared = true): CatalogLinker
    {
        if ($getShared) {
            return static::getSharedInstance('catalogLinker');
        }

        return new CatalogLinker(new TitleRepository(Database::connect()), service('fileMatching'));
    }
}
