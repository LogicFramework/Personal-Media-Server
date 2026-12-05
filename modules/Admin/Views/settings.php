<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<h1 class="h3"><?= esc(lang('Admin.settings.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.settings.help')) ?></p>
<div class="row g-3 align-items-start">
<div class="col-lg-7">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.settings.playback')) ?></h2>
        <form method="post" action="/admin/settings">
            <?= csrf_field() ?>
            <?php foreach ($fields as $name => [, $minimum, $maximum]): ?>
                <div class="mb-3">
                    <label class="form-label" for="<?= $name ?>"><?= esc(lang('Admin.settings.fields.' . $name)) ?></label>
                    <input class="form-control" id="<?= $name ?>" name="<?= $name ?>" type="number" inputmode="numeric" required
                           min="<?= $minimum ?>" max="<?= $maximum ?>" aria-describedby="<?= $name ?>-help"
                           value="<?= esc((string) $values[$name], 'attr') ?>">
                    <div class="form-text" id="<?= $name ?>-help"><?= esc(lang('Admin.settings.descriptions.' . $name)) ?></div>
                </div>
            <?php endforeach ?>
            <?= $password('settings') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.settings.save')) ?></button>
        </form>
    </section>
</div>
<div class="col-lg-5">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.settings.server')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('Admin.settings.serverHelp')) ?></p>
        <dl class="mb-0">
            <dt><?= esc(lang('Admin.settings.mediaRoots')) ?></dt>
            <?php if ($roots === []): ?>
                <dd><?= esc(lang('Admin.settings.notSet')) ?></dd>
            <?php endif ?>
            <?php foreach ($roots as $root): ?>
                <dd class="text-break mb-1" dir="ltr"><?= esc($root) ?></dd>
            <?php endforeach ?>
            <dt class="mt-2"><?= esc(lang('Admin.settings.cachePath')) ?></dt>
            <dd class="text-break mb-0" dir="ltr"><?= esc($cachePath === '' ? lang('Admin.settings.notSet') : $cachePath) ?></dd>
        </dl>
    </section>
    <section class="pms-panel">
        <h2 class="h5"><?= esc(lang('Admin.settings.reset')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('Admin.settings.resetHelp')) ?></p>
        <form method="post" action="/admin/settings/reset">
            <?= csrf_field() ?>
            <?= $password('reset') ?>
            <button class="btn btn-danger" type="submit"><?= esc(lang('Admin.settings.reset')) ?></button>
        </form>
    </section>
</div>
</div>
<?= $this->endSection() ?>
