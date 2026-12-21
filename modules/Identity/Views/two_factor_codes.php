<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel">
    <div class="alert alert-info" role="status"><?= esc($message) ?></div>
    <h1 class="h3 mb-3"><?= esc(lang('Identity.twoFactor.codesTitle')) ?></h1>
    <p><?= esc(lang('Identity.twoFactor.codesHelp')) ?></p>
    <ul class="list-unstyled row row-cols-2 g-2 mb-3 font-monospace fs-5 user-select-all" dir="ltr">
        <?php foreach ($codes as $code): ?>
            <li class="col"><?= esc($code) ?></li>
        <?php endforeach ?>
    </ul>
    <p class="small text-body-secondary"><?= esc(lang('Identity.twoFactor.codesOnce')) ?></p>
    <a class="btn btn-primary" href="/account"><?= esc(lang('Identity.twoFactor.codesDone')) ?></a>
</div>
<?= $this->endSection() ?>
