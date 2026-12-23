<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.report.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.report.help')) ?></p>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.report.duplicates')) ?></h2>
    <?php if ($duplicates === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.report.noneFound')) ?></p><?php endif ?>
    <?php foreach ($duplicates as $group): ?>
        <ul class="small pms-report-group">
            <?php foreach ($group as $file): ?><li class="text-break" dir="ltr"><?= esc($file) ?></li><?php endforeach ?>
        </ul>
    <?php endforeach ?>
</section>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.report.unreadable')) ?></h2>
    <?php if ($unreadable === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.report.noneFound')) ?></p><?php endif ?>
    <ul class="small mb-0 list-unstyled">
        <?php foreach ($unreadable as $u): ?>
            <li class="text-break py-1">
                <span class="d-block fw-semibold" dir="ltr"><?= esc($u['file']) ?></span>
                <?php if ($u['error'] !== '' && ! \App\Support\Demo::on()): ?><span class="d-block text-body-secondary" dir="auto"><?= esc($u['error']) ?></span><?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
</section>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.report.damaged')) ?></h2>
    <p class="small text-body-secondary"><?= esc(lang('Admin.report.checked', [$checks['checked'], $checks['present'], $checks['problems']])) ?></p>
    <?php if ($damaged === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.report.noneFound')) ?></p><?php endif ?>
    <ul class="small mb-0 list-unstyled">
        <?php foreach ($damaged as $d): ?>
            <li class="text-break py-1">
                <span class="d-block fw-semibold" dir="ltr"><?= esc($d['file']) ?></span>
                <span class="d-flex flex-wrap gap-1 my-1">
                    <?php foreach ($d['problems'] as $problem): ?>
                        <span class="pms-tag pms-tag-warning"><?= esc(lang('Admin.report.problems.' . $problem)) ?></span>
                    <?php endforeach ?>
                    <a class="ms-1" href="/admin/playback-check/<?= $d['id'] ?>"><?= esc(lang('Admin.report.why')) ?></a>
                </span>
                <?php if ($d['detail'] !== ''): ?><span class="pms-log d-block" dir="ltr" tabindex="0"><?= esc($d['detail']) ?></span><?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
</section>
<section class="pms-panel">
    <h2 class="h5"><?= esc(lang('Admin.report.missing')) ?></h2>
    <?php if ($missing === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.report.noneFound')) ?></p><?php endif ?>
    <ul class="mb-0">
        <?php foreach ($missing as $m): ?>
            <li><span dir="auto"><?= esc($m['show']) ?></span> · <?= esc(lang('Catalog.season', [$m['season']])) ?>: <span dir="ltr"><?= esc(implode(', ', $m['missing'])) ?></span></li>
        <?php endforeach ?>
    </ul>
</section>
<?= $this->endSection() ?>
