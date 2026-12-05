<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3"><?= esc(lang('Identity.forbidden.title')) ?></h1>
<p><?= esc($message) ?></p>
<p><a href="/"><?= esc(lang('Identity.forbidden.back')) ?></a></p>
<?= $this->endSection() ?>
