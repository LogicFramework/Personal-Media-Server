<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-panel pms-empty">
    <?= icon('lock') ?>
    <h1 class="h4"><?= esc(lang('App.demo.hidden')) ?></h1>
    <a class="btn btn-primary" href="/"><?= esc(lang('Identity.forbidden.back')) ?></a>
</div>
<?= $this->endSection() ?>
