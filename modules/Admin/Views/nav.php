<?php
$groups = [
    'overview'  => ['overview' => '/admin'],
    'accounts'  => ['users' => '/admin/users', 'members' => '/admin/members', 'invitations' => '/admin/invitations', 'folders' => '/admin/folders'],
    'content'   => ['libraries' => '/libraries', 'review' => '/admin/review'],
    'activity'  => ['jobs' => '/admin/jobs', 'streams' => '/admin/streams'],
    'system'    => ['setup' => '/admin/setup', 'settings' => '/admin/settings', 'mail' => '/admin/mail', 'health' => '/admin/health'],
];
?>
<nav class="d-flex flex-wrap gap-3 mb-3" aria-label="<?= esc(lang('Admin.web.nav'), 'attr') ?>">
    <?php foreach ($groups as $group => $entries): ?>
        <div>
            <div class="small text-body-secondary"><?= esc(lang('Admin.web.groups.' . $group)) ?></div>
            <ul class="nav nav-pills gap-1">
                <?php foreach ($entries as $key => $href): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= $section === $key ? 'active' : '' ?>" href="<?= esc($href, 'attr') ?>"
                           <?= $section === $key ? 'aria-current="page"' : '' ?>><?= esc(lang(in_array($key, ['members', 'invitations', 'mail'], true) ? 'AccessAdmin.nav.' . $key : 'Admin.web.sections.' . $key)) ?></a>
                    </li>
                <?php endforeach ?>
            </ul>
        </div>
    <?php endforeach ?>
</nav>
