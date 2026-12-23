<?php
$groups = [
    'overview'  => ['overview' => '/admin'],
    'accounts'  => ['users' => '/admin/users', 'members' => '/admin/members', 'invitations' => '/admin/invitations', 'folders' => '/admin/folders'],
    'content'   => ['libraries' => '/libraries', 'review' => '/admin/review', 'report' => '/admin/report', 'episodes' => '/admin/episodes', 'storage' => '/admin/storage'],
    'activity'  => ['jobs' => '/admin/jobs', 'streams' => '/admin/streams', 'viewing' => '/admin/viewing', 'statistics' => '/admin/statistics', 'requests' => '/admin/requests'],
    'system'    => ['server' => '/admin/server', 'setup' => '/admin/setup', 'settings' => '/admin/settings', 'integrations' => '/admin/integrations', 'import' => '/admin/import', 'mail' => '/admin/mail', 'update' => '/admin/update', 'health' => '/admin/health'],
];

// What needs a look, shown as a number beside the section that deals with it.
// The public demo shows none of the host's state: no badges and no banners.
$demo   = \App\Support\Demo::on();
$counts = $demo ? [] : service('overview')->counts();
$badges = $demo ? [] : [
    'jobs'   => (int) $counts['failed'],
    'health' => (int) ($counts['problems'] ?? 0),
    'setup'  => $counts['setup_open'] ? 1 : 0,
];

// One icon per section, from the sprite (public/assets/icons.svg).
$icons = [
    'overview' => 'dashboard', 'users' => 'user', 'members' => 'users', 'invitations' => 'mail', 'folders' => 'folder',
    'libraries' => 'collection', 'review' => 'search', 'report' => 'chart', 'episodes' => 'tv', 'storage' => 'disk',
    'jobs' => 'list', 'streams' => 'play', 'viewing' => 'eye', 'statistics' => 'chart', 'requests' => 'inbox',
    'server' => 'server', 'setup' => 'check', 'settings' => 'settings', 'integrations' => 'bell', 'import' => 'arrow-start', 'mail' => 'mail', 'update' => 'download', 'health' => 'heart',
];

$label = static fn (string $key): string => lang(in_array($key, ['members', 'invitations', 'mail'], true) ? 'AccessAdmin.nav.' . $key : 'Admin.web.sections.' . $key);
?>
<?php if (! $demo && service('updateChecker')->isAvailable() && $section !== 'update'): ?>
    <p class="alert alert-warning py-2" role="status">
        <?= esc(lang('Admin.update.banner')) ?> <a href="/admin/update"><?= esc(lang('Admin.update.bannerLink')) ?></a>
    </p>
<?php endif ?>
<?php if (! $demo && $section !== 'server' && service('serverResources')->hasLowDisk()): ?>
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
                               <?= $section === $key ? 'aria-current="page"' : '' ?>>
                                <?= icon($icons[$key] ?? 'chevron') ?>
                                <span class="pms-adminnav-label"><?= esc($label($key)) ?></span>
                                <?php if (($badges[$key] ?? 0) > 0): ?>
                                    <span class="badge rounded-pill pms-adminnav-badge"><?= $key === 'setup' ? '!' : (int) $badges[$key] ?><span class="visually-hidden"> <?= esc(lang('Admin.web.needsAttention')) ?></span></span>
                                <?php endif ?>
                            </a>
                        </li>
                    <?php endforeach ?>
                </ul>
            </div>
        <?php endforeach ?>
    </div>
</nav>
