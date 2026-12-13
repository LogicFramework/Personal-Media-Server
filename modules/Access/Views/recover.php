<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <h1 class="h3 mb-3"><?= esc(lang('Access.recovery.title')) ?></h1>
    <p><?= esc(lang('Access.recovery.intro')) ?></p>
    <form method="post" action="/recover/<?= esc($token, 'attr') ?>">
        <?= csrf_field() ?>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Access.recovery.signIn')) ?></button>
    </form>
</div>
<?= $this->endSection() ?>
