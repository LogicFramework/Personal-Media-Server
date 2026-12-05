<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <p class="text-body-secondary mb-1"><?= esc(lang('App.tagline')) ?></p>
    <h1 class="h3 mb-3"><?= esc(lang('Identity.login.title')) ?></h1>
    <form method="post" action="/login">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="username"><?= esc(lang('Identity.login.username')) ?></label>
            <input class="form-control" id="username" name="username" type="text" maxlength="30" required autofocus
                   autocomplete="username" autocapitalize="none" spellcheck="false"
                   value="<?= esc((string) session('username'), 'attr') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="password"><?= esc(lang('Identity.login.password')) ?></label>
            <input class="form-control" id="password" name="password" type="password" maxlength="255" required
                   autocomplete="current-password">
        </div>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Identity.login.submit')) ?></button>
    </form>
</div>
<?= $this->endSection() ?>
