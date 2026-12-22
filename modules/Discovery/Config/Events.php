<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Activity\Events\TasteChanged;

// A mark or a finished title: the profile's suggestions are built again a little later.
Events::on(TasteChanged::EVENT, static function (TasteChanged $event): void {
    service('suggestionRuns')->tasteChanged($event->profileId);
});

// The account menu leads to Discover.
Events::on('profile.menu', static function (ArrayObject $items): void {
    $items[] = ['href' => '/suggestions', 'label' => lang('Discovery.title')];
});
