<?php
$groups = [
    'overview'  => ['overview' => '/admin'],
    'accounts'  => ['users' => '/admin/users', 'members' => '/admin/members', 'invitations' => '/admin/invitations', 'folders' => '/admin/folders'],
    'content'   => ['libraries' => '/libraries', 'review' => '/admin/review', 'report' => '/admin/report'],
    'activity'  => ['jobs' => '/admin/jobs', 'streams' => '/admin/streams', 'viewing' => '/admin/viewing', 'requests' => '/admin/requests'],
    'system'    => ['server' => '/admin/server', 'setup' => '/admin/setup', 'settings' => '/admin/settings', 'mail' => '/admin/mail', 'update' => '/admin/update', 'health' => '/admin/health'],
];

$label = static fn (string $key): string => lang(in_array($key, ['members', 'invitations', 'mail'], true) ? 'AccessAdmin.nav.' . $key : 'Admin.web.sections.' . $key);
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
<?php // A sidebar from the large breakpoint up (the page's main area becomes a grid, see app.css), a folding menu below it. ?>
<nav class="pms-adminnav" aria-label="<?= esc(lang('Admin.web.nav'), 'attr') ?>">
    <button class="btn btn-quiet pms-adminnav-toggle d-lg-none" type="button" data-bs-toggle="collapse" data-bs-target="#pms-adminmenu"
            aria-expanded="false" aria-controls="pms-adminmenu">
        <?= icon('filter') ?><span><?= esc(lang('Admin.web.nav')) ?>: <?= esc(array_key_exists($section, array_merge(...array_values($groups))) ? $label($section) : lang('Admin.web.title')) ?></span>
    </button>
    <div class="collapse d-lg-block" id="pms-adminmenu">
        <?php foreach ($groups as $group => $entries): ?>
            <div class="pms-adminnav-group">
                <div class="pms-adminnav-title"><?= esc(lang('Admin.web.groups.' . $group)) ?></div>
                <ul class="nav nav-pills flex-column gap-1">
                    <?php foreach ($entries as $key => $href): ?>
                        <li class="nav-item">
                            <a class="nav-link <?= $section === $key ? 'active' : '' ?>" href="<?= esc($href, 'attr') ?>"
                               <?= $section === $key ? 'aria-current="page"' : '' ?>><?= esc($label($key)) ?></a>
                        </li>
                    <?php endforeach ?>
                </ul>
            </div>
        <?php endforeach ?>
    </div>
</nav>
