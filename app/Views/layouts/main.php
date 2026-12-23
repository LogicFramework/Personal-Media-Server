<?php
/**
 * Page shell. Sections: "content" and "dock" (optional, above the bottom navigation).
 * Variables: $title (optional), $nav (current entry, optional), $preview (optional).
 */
$locale    = service('request')->getLocale();
$direction = in_array(substr($locale, 0, 2), ['ar', 'fa', 'he', 'ur'], true) ? 'rtl' : 'ltr';
$theme     = service('request')->getCookie('pms_theme') === 'light' ? 'light' : 'dark';
$tv        = tv_mode();
$signedIn  = auth()->loggedIn();
$hasNav    = $signedIn && service('activeProfile')->current(auth()->user()) !== null;
$nav       = $nav ?? '';
$preview   = $preview ?? false;
$demo      = \App\Support\Demo::on();
$title     = isset($title) ? $title . ' · ' . lang('App.name') : lang('App.name');

// Label key, address and icon. The design preview keeps its own home and movie pages.
$entries = [
    'home'   => [$preview ? '/preview' : '/', 'home'],
    'movies' => [$preview ? '/preview/movies' : '/movies', 'movie'],
    'shows'  => ['/shows', 'tv'],
    'collections' => ['/collections', 'collection'],
    'calendar' => ['/calendar', 'calendar'],
    'search' => ['/search', 'search'],
];

// Only for accounts that can set up libraries; the others reach shared ones from the profile menu.
if ($hasNav && service('libraryAccess')->canCreate(new \Modules\Library\Services\Actor((int) auth()->user()->id, auth()->user()->inGroup('admin')))) {
    $entries['libraries'] = ['/libraries', 'folder'];
}
?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $direction ?>" data-bs-theme="<?= $theme ?>"<?= $tv ? ' data-tv' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="csrf-header" content="<?= esc(csrf_header(), 'attr') ?>">
    <meta name="csrf-token" content="<?= esc(csrf_hash(), 'attr') ?>">
    <title><?= esc($title) ?></title>
    <?php // Static files, so a browser reads them without signing in. There is no service worker: nothing private is kept. ?>
    <meta name="theme-color" content="<?= $theme === 'light' ? '#f6f5f2' : '#111214' ?>">
    <link rel="manifest" href="/manifest.json">
    <link rel="icon" href="/assets/app-icons/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="stylesheet" href="/assets/vendor/bootstrap-5.3.9/bootstrap<?= $direction === 'rtl' ? '.rtl' : '' ?>.min.css">
    <link rel="stylesheet" href="<?= esc(asset('/assets/css/app.css'), 'attr') ?>">
    <script src="/assets/vendor/bootstrap-5.3.9/bootstrap.bundle.min.js" defer></script>
    <script type="module" src="<?= esc(asset('/assets/js/app.js'), 'attr') ?>"></script>
</head>
<body class="<?= $hasNav ? 'pms-has-dock' : '' ?>"<?= $demo ? ' data-demo' : '' ?>>
    <?php // Evening backdrop: a blurred picture of the title on show, else a soft glow. Decoration only. ?>
    <div class="pms-ambient" aria-hidden="true"><?= $this->renderSection('ambient') ?></div>
    <a class="visually-hidden-focusable d-inline-block p-2" href="#content"><?= esc(lang('App.nav.skip')) ?></a>
    <?php if ($demo): ?>
        <?= view('components/demo_banner', [], ['saveData' => false]) ?>
    <?php endif ?>
    <header class="pms-header">
        <div class="container d-flex align-items-center gap-3 py-2">
            <a class="pms-brand" href="<?= $preview ? '/preview' : '/' ?>">
                <?= icon('play') ?><span class="text-truncate"><?= esc(lang('App.name')) ?></span>
            </a>
            <?php if ($hasNav): ?>
                <nav class="pms-topnav d-none d-md-flex gap-3" aria-label="<?= esc(lang('App.nav.main'), 'attr') ?>">
                    <?php foreach ($entries as $key => [$href]): ?>
                        <?php if ($key !== 'search'): ?>
                            <?php // Below 992 px the calendar is in the profile menu and the short labels stand, so the header keeps to one line. ?>
                            <a href="<?= $href ?>" <?= $key === 'calendar' ? 'class="pms-topnav-wide" ' : '' ?><?= $nav === $key ? 'aria-current="page"' : '' ?>><?php if (! in_array($key, ['shows', 'collections'], true)): ?><?= esc(lang('App.nav.' . $key)) ?><?php else: ?><span class="pms-nav-long"><?= esc(lang('App.nav.' . $key)) ?></span><span class="pms-nav-short"><?= esc(lang('App.nav.short.' . $key)) ?></span><?php endif ?></a>
                        <?php endif ?>
                    <?php endforeach ?>
                </nav>
            <?php endif ?>
            <div class="d-flex flex-shrink-0 align-items-center gap-2 ms-auto">
                <?php if ($hasNav): ?>
                    <a class="btn btn-sm btn-quiet d-none d-md-inline-flex" href="/search"
                       aria-label="<?= esc(lang('App.nav.search'), 'attr') ?>"><?= icon('search') ?></a>
                <?php endif ?>
                <?php if ($hasNav && ! $preview && ! $demo && isset($entries['libraries'])): ?>
                    <?php // For whoever sets up libraries: new files are found without opening the libraries first. ?>
                    <form method="post" action="/libraries/scan-all" class="d-inline-flex">
                        <?= csrf_field() ?>
                        <input type="hidden" name="return" value="<?= esc('/' . ltrim(service('request')->getUri()->getPath(), '/'), 'attr') ?>">
                        <button type="submit" class="btn btn-sm btn-quiet"
                                aria-label="<?= esc(lang('App.nav.scan'), 'attr') ?>"
                                title="<?= esc(lang('App.nav.scan'), 'attr') ?>"><?= icon('refresh') ?></button>
                    </form>
                <?php endif ?>
                <?php if ($hasNav && ! $demo && auth()->user()->inGroup('admin')): ?>
                    <a class="pms-activity" href="/admin/jobs" data-activity-pill data-url="/admin/jobs/status" data-state="idle"
                       title="<?= esc(lang('Admin.activity.open'), 'attr') ?>">
                        <span class="pms-activity-dot" aria-hidden="true"></span>
                        <span class="pms-activity-text" data-activity-text><?= esc(lang('Admin.activity.summary.idle')) ?></span>
                    </a>
                <?php endif ?>
                <?php if ($hasNav && ! $preview): ?>
                    <?php
                    // New movies and episodes, and newer versions for administrators. Without JavaScript the bell is a link to the page.
                    $unread    = service('notifications')->unread(new \Modules\Library\Services\Actor((int) auth()->user()->id, auth()->user()->inGroup('admin')));
                    $bellLabel = $unread > 0 ? lang('App.nav.notificationsUnread', [$unread]) : lang('App.nav.notifications');
                    ?>
                    <div class="dropdown" data-notifications>
                        <a class="btn btn-sm btn-quiet pms-bell" href="/notifications" role="button" data-bs-toggle="dropdown" data-bs-auto-close="outside"
                           aria-expanded="false" aria-label="<?= esc($bellLabel, 'attr') ?>" title="<?= esc(lang('App.nav.notifications'), 'attr') ?>">
                            <?= icon('bell') ?><span class="pms-bell-count" data-notification-count<?= $unread > 0 ? '' : ' hidden' ?>><?= $unread > 99 ? '99+' : $unread ?></span>
                        </a>
                        <div class="dropdown-menu dropdown-menu-end pms-notes-menu p-0" data-notification-panel data-url="/notifications/panel"
                             data-failed="<?= esc(lang('Browse.notifications.failed'), 'attr') ?>"></div>
                    </div>
                <?php endif ?>
                <button type="button" class="btn btn-sm btn-quiet" data-theme-toggle
                        aria-label="<?= esc(lang('App.nav.theme'), 'attr') ?>"
                        title="<?= esc(lang('App.nav.theme'), 'attr') ?>"><?= icon('theme') ?></button>
                <?php if ($signedIn): ?>
                    <?= view('Modules\Identity\Views\menu', [], ['saveData' => false]) ?>
                <?php endif ?>
            </div>
        </div>
    </header>
    <main id="content" class="container py-3 py-md-4">
        <?php if ($preview): ?>
            <p class="small text-body-secondary"><?= esc(lang('Preview.notice')) ?></p>
        <?php endif ?>
        <?php if (is_string(session('message'))): ?>
            <div class="alert alert-info" role="status"><?= esc(session('message')) ?></div>
        <?php endif ?>
        <?php if (is_string(session('error'))): ?>
            <div class="alert alert-danger" role="alert"><?= esc(session('error')) ?></div>
        <?php endif ?>
        <?= $this->renderSection('content') ?>
    </main>
    <?php if (! $hasNav): ?>
        <footer class="container pb-4"><?= view('components/credit', [], ['saveData' => false]) ?></footer>
    <?php endif ?>
    <?php if ($hasNav): ?>
        <div class="pms-dock">
            <?= $this->renderSection('dock') ?>
            <nav class="pms-bottomnav d-md-none" aria-label="<?= esc(lang('App.nav.main'), 'attr') ?>">
                <?php foreach (array_diff_key($entries, ['calendar' => true]) as $key => [$href, $symbol]): ?>
                    <?php // Six entries fit a phone; the calendar is in the profile menu there. ?>
                    <a href="<?= $href ?>" <?= $nav === $key ? 'aria-current="page"' : '' ?>>
                        <?= icon($symbol) ?><span><?= esc(lang('App.nav.short.' . $key)) ?></span>
                    </a>
                <?php endforeach ?>
            </nav>
        </div>
    <?php endif ?>
</body>
</html>
