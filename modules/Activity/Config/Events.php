<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Catalog\Events\TitlesLinked;
use Modules\Catalog\Events\TitlesReplaced;

Events::on(TitlesReplaced::EVENT, static function (TitlesReplaced $event): void {
    service('moveActivity')->handle($event);
});

// New movies and episodes for the header bell. It runs inside the link job, after the commit; a
// missed announcement is caught by the next one, which looks at the whole notification window.
Events::on(TitlesLinked::EVENT, static function (TitlesLinked $event): void {
    service('notifications')->recordAdded($event->libraryId);
});
