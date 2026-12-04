<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3"><?= esc(lang('App.home.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('App.home.empty')) ?></p>
<?= $this->endSection() ?>
