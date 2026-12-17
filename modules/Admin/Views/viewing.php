<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\\Admin\\Views\\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$when  = static fn (int $time): string => gmdate('Y-m-d H:i', $time) . ' UTC';
$hours = static fn (int $seconds): string => $seconds < 3600 ? (int) round($seconds / 60) . ' min' : number_format($seconds / 3600, 1, '.', '') . ' h';
?>
<h1 class="h3"><?= esc(lang('Admin.viewing.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.viewing.help')) ?> <a href="/admin/streams"><?= esc(lang('Admin.viewing.nowLink')) ?></a></p>
<div class="row g-3 mb-3">
    <div class="col-xl-7">
        <section class="pms-panel h-100">
            <h2 class="h5"><?= esc(lang('Admin.viewing.members')) ?></h2>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                <thead><tr><th><?= esc(lang('Admin.viewing.member')) ?></th><th><?= esc(lang('Admin.viewing.viewings')) ?></th><th><?= esc(lang('Admin.viewing.time')) ?></th><th><?= esc(lang('Admin.viewing.last')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($summary['members'] as $m): ?>
                    <tr>
                        <td><a href="/admin/viewing?user=<?= $m['userId'] ?>" dir="auto"><?= esc($m['username']) ?></a></td>
                        <td><?= $m['viewings'] ?></td>
                        <td dir="ltr"><?= esc($hours($m['seconds'])) ?></td>
                        <td dir="ltr"><?= $m['lastAt'] === null ? '–' : esc($when($m['lastAt'])) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table></div>
        </section>
    </div>
    <div class="col-xl-5">
        <section class="pms-panel h-100">
            <h2 class="h5"><?= esc(lang('Admin.viewing.top')) ?></h2>
            <?php if ($summary['titles'] === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.viewing.none')) ?></p><?php endif ?>
            <ol class="mb-0 ps-3">
                <?php foreach ($summary['titles'] as $t): ?>
                    <li><span dir="auto"><?= esc($t['title']) ?></span> <span class="small text-body-secondary"><?= esc(lang('Admin.viewing.topLine', [(int) $t['viewers'], (int) $t['viewings']])) ?></span></li>
                <?php endforeach ?>
            </ol>
        </section>
    </div>
</div>
<section class="pms-panel">
    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
        <h2 class="h5 mb-0 me-auto"><?= esc(lang('Admin.viewing.history')) ?></h2>
        <?php if ($user !== null): ?><a class="btn btn-sm btn-outline-secondary" href="/admin/viewing"><?= esc(lang('Admin.viewing.everyone')) ?></a><?php endif ?>
    </div>
    <?php if ($rows === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.viewing.none')) ?></p><?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($rows as $r): ?>
            <li class="list-group-item px-0">
                <div class="d-flex flex-wrap gap-2 align-items-baseline">
                    <strong dir="auto"><?= esc($r['username']) ?></strong>
                    <span dir="auto" class="text-break"><?= esc($r['title']) ?><?= $r['season'] !== null ? ' · ' . esc(lang('Browse.code', [$r['season'], $r['episode']])) : '' ?></span>
                </div>
                <span class="small text-body-secondary" dir="ltr"><?= esc($when($r['startedAt'])) ?> → <?= esc(gmdate('H:i', $r['endedAt']) . ' UTC') ?> · <?= esc(lang($r['completed'] ? 'Browse.history.completed' : 'Browse.history.stopped')) ?></span>
            </li>
        <?php endforeach ?>
    </ul>
    <?= view('Modules\Browse\Views\pager', ['page' => $page, 'pages' => $pages, 'path' => '/admin/viewing', 'query' => $user === null ? [] : ['user' => $user]], ['saveData' => false]) ?>
</section>
<?= $this->endSection() ?>
