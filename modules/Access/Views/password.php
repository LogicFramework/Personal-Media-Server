<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <h1 class="h3 mb-3"><?= esc(lang('Access.login.passwordTitle')) ?></h1>
    <?php if (! \App\Support\Demo::on()): ?>
        <p class="text-body-secondary"><?= esc(lang('Access.login.passwordIntro')) ?></p>
    <?php endif ?>
    <form method="post" action="/login/password">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="username"><?= esc(lang('Identity.login.username')) ?></label>
            <input class="form-control" id="username" name="username" type="text" maxlength="30" required autofocus
                   autocomplete="username" autocapitalize="none" spellcheck="false" value="<?= esc($username, 'attr') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="password"><?= esc(lang('Identity.login.password')) ?></label>
            <input class="form-control" id="password" name="password" type="password" maxlength="255" required autocomplete="current-password"<?php if ($demoPassword !== null): ?> value="<?= esc($demoPassword, 'attr') ?>"<?php endif ?>>
        </div>
        <?= view('Modules\Access\Views\_captcha', ['captcha' => $captcha], ['saveData' => false]) ?>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Identity.login.submit')) ?></button>
    </form>
    <?php if ($demoPassword === null): ?>
        <p class="mt-3 mb-0 small"><a href="/login"><?= esc(lang('Access.login.useEmail')) ?></a></p>
    <?php endif ?>
</div>
<?= $this->endSection() ?>
