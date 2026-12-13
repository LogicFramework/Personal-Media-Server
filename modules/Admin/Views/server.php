<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\\Admin\\Views\\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$gib = static fn (int $bytes): string => number_format($bytes / 1_073_741_824, 1, '.', '') . ' GB';
$mib = static fn (int $bytes): string => $bytes >= 1_073_741_824 ? $gib($bytes) : number_format($bytes / 1_048_576, 1, '.', '') . ' MB';
?>
<h1 class="h3"><?= esc(lang('Admin.server.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.server.help')) ?></p>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.server.disks')) ?></h2>
    <?php foreach ($disks as $disk): ?>
        <div class="mb-3">
            <div class="d-flex flex-wrap gap-2 align-items-baseline">
                <strong><?= esc($disk['label'] === 'data' ? lang('Admin.server.diskData') : ($disk['label'] === 'cache' ? lang('Admin.server.diskCache') : lang('Admin.server.folder', [$disk['label']]))) ?></strong>
                <span dir="ltr"><?= esc(lang('Admin.server.free', [$gib($disk['free']), $gib($disk['total']), $disk['percent']])) ?></span>
                <?php if ($disk['low']): ?><span class="pms-tag pms-tag-warning"><?= esc(lang('Admin.server.low')) ?></span><?php endif ?>
            </div>
            <progress class="pms-progress pms-progress-line" max="100" value="<?= (int) round(100 - $disk['percent']) ?>" aria-hidden="true"></progress>
        </div>
    <?php endforeach ?>
    <?php if ($disks === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.server.noDisks')) ?></p><?php endif ?>
</section>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.server.sizes')) ?></h2>
    <dl class="row mb-3">
        <?php foreach ($sizes as $name => $bytes): ?>
            <dt class="col-sm-4"><?= esc(lang(['database' => 'Admin.server.sizeDatabase', 'artwork' => 'Admin.server.sizeArtwork', 'subtitles' => 'Admin.server.sizeSubtitles', 'backups' => 'Admin.server.sizeBackups', 'hls' => 'Admin.server.sizeHls'][$name])) ?></dt>
            <dd class="col-sm-8" dir="ltr"><?= esc($mib((int) $bytes)) ?></dd>
        <?php endforeach ?>
    </dl>
    <form method="post" action="/admin/server/clean">
        <?= csrf_field() ?>
        <button class="btn btn-outline-primary" type="submit"><?= esc(lang('Admin.server.clean')) ?></button>
        <span class="small text-body-secondary d-block mt-2"><?= esc(lang('Admin.server.cleanHelp')) ?></span>
    </form>
</section>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.server.alertsTitle')) ?></h2>
    <p class="text-body-secondary"><?= esc(lang('Admin.server.alertsHelp')) ?></p>
    <?php if (! $mail): ?><p class="alert alert-warning"><?= esc(lang('Admin.server.alertsNoMail')) ?> <a href="/admin/mail"><?= esc(lang('Admin.server.alertsMailLink')) ?></a></p><?php endif ?>
    <form method="post" action="/admin/server/alerts">
        <?= csrf_field() ?>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="alerts-on" name="enabled" value="1"<?= $alerts ? ' checked' : '' ?>>
            <label class="form-check-label" for="alerts-on"><?= esc(lang('Admin.server.alertsOn')) ?></label>
        </div>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.update.save')) ?></button>
    </form>
</section>
<?= $this->endSection() ?>
