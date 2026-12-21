<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel">
    <h1 class="h3 mb-3"><?= esc(lang('Identity.twoFactor.setupTitle')) ?></h1>
    <ol class="pms-steps ps-3">
        <li class="mb-3"><?= esc(lang('Identity.twoFactor.step1')) ?></li>
        <li class="mb-3">
            <?= esc(lang('Identity.twoFactor.step2')) ?>
            <div class="my-3 text-center">
                <img class="img-fluid bg-white p-2 rounded" src="<?= esc($qr, 'attr') ?>" width="240" height="240"
                     alt="<?= esc(lang('Identity.twoFactor.qrAlt'), 'attr') ?>">
            </div>
            <p class="mb-1"><?= esc(lang('Identity.twoFactor.manual')) ?></p>
            <p class="mb-1"><code class="fs-5 user-select-all text-break" dir="ltr"><?= esc(trim(chunk_split($secret, 4, ' '))) ?></code></p>
            <p class="small text-body-secondary mb-1"><?= esc(lang('Identity.twoFactor.manualHelp')) ?></p>
            <p class="small mb-0"><a class="text-break" href="<?= esc($uri, 'attr') ?>" dir="ltr"><?= esc(lang('Identity.twoFactor.openLink')) ?></a></p>
        </li>
        <li><?= esc(lang('Identity.twoFactor.step3')) ?></li>
    </ol>
    <form method="post" action="/account/two-factor/enable">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="code"><?= esc(lang('Identity.twoFactor.code')) ?></label>
            <input class="form-control form-control-lg text-center pms-code" id="code" name="code" type="text" required autofocus
                   inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" minlength="6" autocomplete="one-time-code" spellcheck="false">
        </div>
        <div class="mb-3">
            <label class="form-label" for="two-factor-password"><?= esc(lang('Identity.account.currentPassword')) ?></label>
            <input class="form-control" id="two-factor-password" name="password" type="password" maxlength="255" required autocomplete="current-password">
        </div>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Identity.twoFactor.turnOn')) ?></button>
    </form>
    <p class="mt-3 mb-0 small"><a href="/account"><?= esc(lang('Identity.twoFactor.notNow')) ?></a></p>
</div>
<?= $this->endSection() ?>
