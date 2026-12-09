<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Sources\Config\Sources;

// Entries in the navigation of other modules, only while the module is switched on.
Events::on('admin.navigation', static function (ArrayObject $items): void {
    if (config(Sources::class)->enabled) {
        $items['sources'] = ['href' => '/admin/sources', 'label' => lang('Sources.web.title')];
    }
});

// The shows a profile follows from a source are listed with the others.
Events::on('browse.shows', static function (ArrayObject $items, int $profileId = 0): void {
    if (! config(Sources::class)->enabled) {
        return;
    }

    foreach (service('sourceTracking')->listed($profileId) as $show) {
        $items[] = [
            'name'   => $show['name'],
            'url'    => '/following/' . $show['id'],
            'note'   => implode(' · ', array_filter([$show['year'] === null ? null : (string) $show['year'], lang('Sources.following.fromSource')])),
            'poster' => $show['poster'] ? '/following/' . $show['id'] . '/poster' : null,
        ];
    }
});

Events::on('profile.menu', static function (ArrayObject $items): void {
    if (config(Sources::class)->enabled) {
        $items['following'] = ['href' => '/following', 'label' => lang('Sources.following.title')];
    }
});
