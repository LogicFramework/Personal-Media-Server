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

Events::on('profile.menu', static function (ArrayObject $items): void {
    if (config(Sources::class)->enabled) {
        $items['following'] = ['href' => '/following', 'label' => lang('Sources.following.title')];
    }
});
