<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-panel pms-empty">
    <?= icon('lock') ?>
    <h1 class="h4"><?= esc(lang('Identity.forbidden.title')) ?></h1>
    <p><?= esc($message) ?></p>
    <a class="btn btn-primary" href="/"><?= esc(lang('Identity.forbidden.back')) ?></a>
</div>
<?= $this->endSection() ?>
