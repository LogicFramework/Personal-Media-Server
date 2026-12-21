<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <h1 class="h3 mb-3"><?= esc(lang('Access.twoFactor.title')) ?></h1>
    <p class="fs-5"><?= esc(lang('Access.twoFactor.intro')) ?></p>
    <form method="post" action="/login/two-factor">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="code"><?= esc(lang('Access.twoFactor.code')) ?></label>
            <input class="form-control form-control-lg text-center pms-code" id="code" name="code" type="text" required autofocus
                   inputmode="text" maxlength="20" minlength="6" autocomplete="one-time-code" spellcheck="false" autocapitalize="off"
                   aria-describedby="code-help">
            <div class="form-text" id="code-help"><?= esc(lang('Access.twoFactor.codeHelp')) ?></div>
        </div>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Access.login.verify')) ?></button>
    </form>
    <p class="mt-3 small text-body-secondary"><?= esc(lang('Access.twoFactor.lost')) ?></p>
    <p class="mb-0 small"><a href="/login"><?= esc(lang('Access.twoFactor.startOver')) ?></a></p>
</div>
<?= $this->endSection() ?>
