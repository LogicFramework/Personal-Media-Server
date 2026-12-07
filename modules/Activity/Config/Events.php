<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Catalog\Events\TitlesReplaced;

Events::on(TitlesReplaced::EVENT, static function (TitlesReplaced $event): void {
    service('moveActivity')->handle($event);
});
