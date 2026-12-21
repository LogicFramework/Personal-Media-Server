<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Activity\Events\TasteChanged;
use Modules\Library\Services\Actor;

// A mark or a finished title: the profile's suggestions are built again a little later.
Events::on(TasteChanged::EVENT, static function (TasteChanged $event): void {
    service('suggestionRuns')->tasteChanged($event->profileId);
});

// The account menu leads to Discover, for an account that has it.
Events::on('profile.menu', static function (ArrayObject $items): void {
    $account = auth()->user();

    if ($account !== null && service('suggestionPages')->isOpenTo(Actor::of($account))) {
        $items[] = ['href' => '/suggestions', 'label' => lang('Discovery.title')];
    }
});
