<?php
$groups = [
    'overview'  => ['overview' => '/admin'],
    'accounts'  => ['users' => '/admin/users', 'members' => '/admin/members', 'invitations' => '/admin/invitations', 'folders' => '/admin/folders'],
    'content'   => ['libraries' => '/libraries', 'review' => '/admin/review', 'report' => '/admin/report'],
    'activity'  => ['jobs' => '/admin/jobs', 'streams' => '/admin/streams', 'viewing' => '/admin/viewing', 'requests' => '/admin/requests'],
    'system'    => ['server' => '/admin/server', 'setup' => '/admin/setup', 'settings' => '/admin/settings', 'mail' => '/admin/mail', 'update' => '/admin/update', 'health' => '/admin/health'],
];
?>
<?php if (service('updateChecker')->isAvailable() && $section !== 'update'): ?>
    <p class="alert alert-warning py-2" role="status">
        <?= esc(lang('Admin.update.banner')) ?> <a href="/admin/update"><?= esc(lang('Admin.update.bannerLink')) ?></a>
    </p>
<?php endif ?>
<?php if ($section !== 'server' && service('serverResources')->hasLowDisk()): ?>
    <p class="alert alert-danger py-2" role="alert">
        <?= esc(lang('Admin.server.banner')) ?> <a href="/admin/server"><?= esc(lang('Admin.server.bannerLink')) ?></a>
    </p>
<?php endif ?>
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
