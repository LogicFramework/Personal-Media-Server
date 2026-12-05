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
];
?>
<nav class="mb-3" aria-label="<?= esc(lang('Admin.web.nav'), 'attr') ?>">
    <ul class="nav nav-pills gap-1">
        <?php foreach ($entries as $key => $href): ?>
            <li class="nav-item">
                <a class="nav-link <?= $section === $key ? 'active' : '' ?>" href="<?= $href ?>"
                   <?= $section === $key ? 'aria-current="page"' : '' ?>><?= esc(lang('Admin.web.sections.' . $key)) ?></a>
            </li>
        <?php endforeach ?>
    </ul>
</nav>
