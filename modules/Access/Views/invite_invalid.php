<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <h1 class="h3 mb-3"><?= esc(lang('Access.invite.invalidTitle')) ?></h1>
    <p><?= esc(lang('Access.error.invitation_not_found')) ?></p>
    <p class="mb-0"><a href="/login"><?= esc(lang('Access.login.title')) ?></a></p>
</div>
<?= $this->endSection() ?>
