<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <h1 class="h3 mb-3"><?= esc(lang('Access.login.codeTitle')) ?></h1>
    <p class="fs-5"><?= esc(lang('Access.login.codeSent', [$email])) ?></p>
    <ol class="pms-steps ps-3 mb-3">
        <li><?= esc(lang('Access.login.codeStep1')) ?></li>
        <li><?= esc(lang('Access.login.codeStep2')) ?></li>
        <li><?= esc(lang('Access.login.codeStep3')) ?></li>
    </ol>
    <p class="small text-body-secondary"><?= esc(lang('Access.login.codeSpam')) ?></p>
    <form method="post" action="<?= esc($action, 'attr') ?>">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="code"><?= esc(lang('Access.login.code')) ?></label>
            <input class="form-control form-control-lg text-center pms-code" id="code" name="code" type="text" required autofocus
                   inputmode="numeric" pattern="[0-9]{6}" maxlength="6" minlength="6" autocomplete="one-time-code" spellcheck="false"
                   aria-describedby="code-help">
            <div class="form-text" id="code-help"><?= esc(lang('Access.login.codeHelp')) ?></div>
        </div>
        <button class="btn btn-primary w-100" type="submit"><?= esc($purpose === 'invitation' ? lang('Access.login.acceptAndSignIn') : lang('Access.login.verify')) ?></button>
    </form>
    <form method="post" action="<?= esc($resend, 'attr') ?>" class="mt-3">
        <?= csrf_field() ?>
        <?= view('Modules\Access\Views\_captcha', ['captcha' => $captcha], ['saveData' => false]) ?>
        <button class="btn btn-link p-0" type="submit"><?= esc(lang('Access.login.resend')) ?></button>
        <span class="small text-body-secondary"><?= esc(lang('Access.login.resendHelp')) ?></span>
    </form>
    <p class="mt-3 mb-0 small"><a href="/login"><?= esc(lang('Access.login.otherEmail')) ?></a></p>
</div>
<?= $this->endSection() ?>
