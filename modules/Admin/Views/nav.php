<?php
$entries = [
    'overview'  => '/admin',
    'users'     => '/admin/users',
    'review'    => '/admin/review',
    'libraries' => '/libraries',
    'folders'   => '/admin/folders',
    'streams'   => '/admin/streams',
    'jobs'      => '/admin/jobs',
    'settings'  => '/admin/settings',
    'health'    => '/admin/health',
    'setup'     => '/admin/setup',
];
$items = [];

foreach ($entries as $key => $href) {
    $items[$key] = ['href' => $href, 'label' => lang('Admin.web.sections.' . $key)];
}
?>
<nav class="mb-3" aria-label="<?= esc(lang('Admin.web.nav'), 'attr') ?>">
    <ul class="nav nav-pills gap-1">
        <?php foreach ($items as $key => $item): ?>
            <li class="nav-item">
                <a class="nav-link <?= $section === $key ? 'active' : '' ?>" href="<?= esc($item['href'], 'attr') ?>"
                   <?= $section === $key ? 'aria-current="page"' : '' ?>><?= esc($item['label']) ?></a>
            </li>
        <?php endforeach ?>
    </ul>
</nav>
