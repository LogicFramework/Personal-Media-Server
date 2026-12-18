<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.statistics.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.statistics.help')) ?></p>
<?= view('Modules\Browse\Views\stats-body', ['stats' => $stats, 'base' => '/admin/statistics', 'people' => true], ['saveData' => false]) ?>
<?= $this->endSection() ?>
