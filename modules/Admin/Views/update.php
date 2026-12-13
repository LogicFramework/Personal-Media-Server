<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.update.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.update.help', [$repo])) ?></p>
<section class="pms-panel mb-3">
    <?= view('Modules\Admin\Views\update_panel', get_defined_vars() + ['back' => 'admin'], ['saveData' => false]) ?>
</section>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.update.dailyTitle')) ?></h2>
    <p class="text-body-secondary"><?= esc(lang('Admin.update.dailyHelp')) ?></p>
    <form method="post" action="/admin/update/auto">
        <?= csrf_field() ?>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="update-daily" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
            <label class="form-check-label" for="update-daily"><?= esc(lang('Admin.update.daily')) ?></label>
        </div>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.update.save')) ?></button>
    </form>
</section>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.update.howTitle')) ?></h2>
    <p class="mb-0 text-body-secondary"><?= esc(lang('Admin.update.how')) ?></p>
</section>
<?= $this->endSection() ?>
