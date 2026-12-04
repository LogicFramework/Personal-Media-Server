<?php
/**
 * Page shell. Sections: "content". Variables: $title (optional).
 */
$locale    = service('request')->getLocale();
$direction = in_array(substr($locale, 0, 2), ['ar', 'fa', 'he', 'ur'], true) ? 'rtl' : 'ltr';
$theme     = service('request')->getCookie('pms_theme') === 'light' ? 'light' : 'dark';
$signedIn  = auth()->loggedIn();
$title     = isset($title) ? $title . ' · ' . lang('App.name') : lang('App.name');
?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $direction ?>" data-bs-theme="<?= $theme ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="csrf-header" content="<?= esc(csrf_header(), 'attr') ?>">
    <meta name="csrf-token" content="<?= esc(csrf_hash(), 'attr') ?>">
    <title><?= esc($title) ?></title>
    <link rel="stylesheet" href="/assets/vendor/bootstrap-5.3.9/bootstrap<?= $direction === 'rtl' ? '.rtl' : '' ?>.min.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <script src="/assets/vendor/bootstrap-5.3.9/bootstrap.bundle.min.js" defer></script>
    <script type="module" src="/assets/js/app.js"></script>
</head>
<body>
    <a class="visually-hidden-focusable d-inline-block p-2" href="#content"><?= esc(lang('App.nav.skip')) ?></a>
    <header class="border-bottom">
        <nav class="navbar navbar-expand-md py-2" aria-label="<?= esc(lang('App.nav.main'), 'attr') ?>">
            <div class="container-fluid flex-nowrap gap-2">
                <a class="navbar-brand fw-semibold text-truncate me-0" href="/"><?= esc(lang('App.name')) ?></a>
                <div class="d-flex flex-shrink-0 align-items-center gap-2 ms-auto">
                    <?php if ($signedIn): ?>
                        <a class="nav-link d-none d-sm-inline px-2" href="/"><?= esc(lang('App.nav.home')) ?></a>
                    <?php endif ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-theme-toggle
                            aria-label="<?= esc(lang('App.nav.theme'), 'attr') ?>"
                            title="<?= esc(lang('App.nav.theme'), 'attr') ?>">
                        <span aria-hidden="true">&#9680;</span>
                    </button>
                    <?php if ($signedIn): ?>
                        <?= view('Modules\Identity\Views\menu', [], ['saveData' => false]) ?>
                    <?php endif ?>
                </div>
            </div>
        </nav>
    </header>
    <main id="content" class="container py-4">
        <?php if (is_string(session('message'))): ?>
            <div class="alert alert-info" role="status"><?= esc(session('message')) ?></div>
        <?php endif ?>
        <?php if (is_string(session('error'))): ?>
            <div class="alert alert-danger" role="alert"><?= esc(session('error')) ?></div>
        <?php endif ?>
        <?= $this->renderSection('content') ?>
    </main>
</body>
</html>
