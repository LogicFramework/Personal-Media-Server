<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<div class="pms-page-head">
    <div>
        <h1 class="h3 mb-0"><?= esc(lang('Admin.web.title')) ?></h1>
        <p class="text-body-secondary mb-0"><?= esc(lang('Admin.overview.help')) ?></p>
    </div>
</div>
<?php
$cards = [
    ['/admin/users', 'users', (int) $accounts, 'Admin.overview.accounts', false],
    ['/admin/streams', 'play', (int) $streams, 'Admin.overview.streams', false],
    ['/admin/jobs', 'refresh', (int) $waiting, 'Admin.overview.waiting', false],
    ['/admin/jobs?status=failed', 'close', (int) $failed, 'Admin.overview.failed', $failed > 0],
    ['/admin/health', 'check', $problems === null ? lang('Admin.overview.unchecked') : (int) $problems, 'Admin.overview.problems', $problems !== null && $problems > 0],
];
$attention = array_values(array_filter([
    $setupOpen ? [lang('Admin.overview.setupOpen'), '/admin/setup'] : null,
    $failed > 0 ? [lang('Admin.overview.failedJobs', [(int) $failed]), '/admin/jobs?status=failed'] : null,
    $problems !== null && $problems > 0 ? [lang('Admin.overview.failedChecks', [(int) $problems]), '/admin/health'] : null,
    $problems === null ? [lang('Admin.overview.noCheck'), '/admin/health'] : null,
]));
// The figures describe the server and what other visitors do: the public demo shows none.
$demo = \App\Support\Demo::on();
?>
<?php if ($demo): ?>
    <p class="pms-panel"><?= esc(lang('App.demo.notShown')) ?></p>
<?php else: ?>
<div class="pms-admin-cards">
    <?php foreach ($cards as [$href, $symbol, $value, $label, $alert]): ?>
        <a class="pms-admin-card<?= $alert ? ' is-attention' : '' ?>" href="<?= esc($href, 'attr') ?>">
            <span class="pms-admin-card-icon"><?= icon($symbol) ?></span>
            <span class="pms-admin-card-value<?= is_int($value) ? '' : ' is-text' ?>"><?= esc((string) $value) ?></span>
            <span class="pms-admin-card-label"><?= esc(lang($label)) ?></span>
        </a>
    <?php endforeach ?>
</div>
<?php endif ?>
<div class="row g-3 align-items-start">
    <?php if (! $demo): ?>
    <div class="col-lg-7">
        <section class="pms-panel h-100">
            <h2 class="h5"><?= esc(lang('Admin.overview.attention')) ?></h2>
            <?php if ($attention === []): ?>
                <p class="pms-admin-clear mb-0"><?= icon('check') ?><span><?= esc(lang('Admin.overview.allClear')) ?></span></p>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($attention as [$text, $href]): ?>
                        <li class="list-group-item d-flex flex-wrap align-items-center gap-2 px-0">
                            <span class="me-auto"><?= esc($text) ?></span>
                            <a class="btn btn-sm btn-outline-primary" href="<?= esc($href, 'attr') ?>"><?= esc(lang('Admin.overview.open')) ?></a>
                        </li>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>
        </section>
    </div>
    <?php endif ?>
    <div class="col-lg-5">
        <section class="pms-panel h-100">
            <h2 class="h5"><?= esc(lang('Admin.overview.actions')) ?></h2>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-primary" href="/admin/invitations"><?= icon('plus') ?><?= esc(lang('Admin.users.invite')) ?></a>
                <form method="post" action="/libraries/scan-all">
                    <?= csrf_field() ?>
                    <input type="hidden" name="return" value="/admin">
                    <button class="btn btn-quiet" type="submit"><?= icon('refresh') ?><?= esc(lang('Library.web.scanAll')) ?></button>
                </form>
                <form method="post" action="/admin/health">
                    <?= csrf_field() ?>
                    <button class="btn btn-quiet" type="submit"><?= icon('check') ?><?= esc(lang('Admin.health.run')) ?></button>
                </form>
            </div>
        </section>
    </div>
</div>
<?= $this->endSection() ?>
