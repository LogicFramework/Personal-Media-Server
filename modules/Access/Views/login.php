<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <p class="text-body-secondary mb-1"><?= esc(lang('App.tagline')) ?></p>
    <h1 class="h3 mb-3"><?= esc(lang('Access.login.title')) ?></h1>
    <p class="text-body-secondary"><?= esc(lang('Access.login.intro')) ?></p>
    <form method="post" action="/login">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="email"><?= esc(lang('Access.login.email')) ?></label>
            <input class="form-control" id="email" name="email" type="email" maxlength="254" required autofocus
                   autocomplete="email" autocapitalize="none" spellcheck="false" inputmode="email"
                   value="<?= esc((string) session('email'), 'attr') ?>">
        </div>
        <?= view('Modules\Access\Views\_captcha', ['captcha' => $captcha], ['saveData' => false]) ?>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Access.login.sendCode')) ?></button>
    </form>
    <p class="mt-3 mb-0 small"><a href="/login/password"><?= esc(lang('Access.login.adminLink')) ?></a></p>
</div>
<?php if ($devSignIn ?? false): ?>
    <?php /* Development only, on this machine only (Modules\Access\Services\DevSignIn). */ ?>
    <div class="pms-narrow pms-panel mt-3 border border-warning-subtle">
        <h2 class="h6 mb-1"><?= esc(lang('Access.dev.title')) ?></h2>
        <p class="small text-body-secondary"><?= esc(lang('Access.dev.intro')) ?></p>
        <div class="d-flex flex-wrap gap-2">
            <form method="post" action="/login/dev/admin">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit"><?= esc(lang('Access.dev.admin')) ?></button>
            </form>
            <form method="post" action="/login/dev/guest">
                <?= csrf_field() ?>
                <button class="btn btn-quiet" type="submit"><?= esc(lang('Access.dev.guest')) ?></button>
            </form>
        </div>
    </div>
<?php endif ?>
<?= $this->endSection() ?>
