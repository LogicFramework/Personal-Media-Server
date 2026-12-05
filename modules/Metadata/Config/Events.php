<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Catalog\Events\TitlesLinked;
use Modules\Metadata\Listeners\CatalogTitlesLinked;

Events::on(TitlesLinked::EVENT, CatalogTitlesLinked::handle(...));
