<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <p class="text-body-secondary mb-1"><?= esc(lang('App.tagline')) ?></p>
    <h1 class="h3 mb-3"><?= esc(lang('Identity.setup.title')) ?></h1>
    <p><?= esc(lang('Identity.setup.intro')) ?></p>
    <details class="mb-3">
        <summary><?= esc(lang('Identity.setup.noCode')) ?></summary>
        <p class="mt-2 mb-1"><?= esc(lang('Identity.setup.noCodeHelp')) ?></p>
        <pre class="bg-body-tertiary p-2 rounded"><code><?= esc(lang(ENVIRONMENT === 'development' ? 'Identity.setup.commandDevelopment' : 'Identity.setup.command')) ?></code></pre>
        <?php if (ENVIRONMENT !== 'development'): ?>
            <p class="form-text"><?= esc(lang('Identity.setup.commandSource')) ?></p>
        <?php endif ?>
    </details>
    <form method="post" action="/setup" autocomplete="off">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="code"><?= esc(lang('Identity.setup.code')) ?></label>
            <input class="form-control" id="code" name="code" type="text" maxlength="40" required autofocus
                   autocomplete="off" autocapitalize="none" spellcheck="false" inputmode="text">
        </div>
        <div class="mb-3">
            <label class="form-label" for="username"><?= esc(lang('Identity.login.username')) ?></label>
            <input class="form-control" id="username" name="username" type="text" maxlength="30" required
                   autocomplete="username" autocapitalize="none" spellcheck="false"
                   value="<?= esc((string) session('username'), 'attr') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="email"><?= esc(lang('Identity.setup.email')) ?></label>
            <input class="form-control" id="email" name="email" type="email" maxlength="254"
                   autocomplete="email" autocapitalize="none" spellcheck="false" aria-describedby="email-help">
            <div class="form-text" id="email-help"><?= esc(lang('Identity.setup.emailHelp')) ?></div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="password"><?= esc(lang('Identity.setup.password')) ?></label>
            <input class="form-control" id="password" name="password" type="password" minlength="10" maxlength="255" required
                   autocomplete="new-password">
        </div>
        <div class="mb-3">
            <label class="form-label" for="password_again"><?= esc(lang('Identity.cli.passwordAgain')) ?></label>
            <input class="form-control" id="password_again" name="password_again" type="password" minlength="10" maxlength="255" required
                   autocomplete="new-password">
        </div>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Identity.setup.submit')) ?></button>
    </form>
</div>
<script type="module" src="<?= esc(asset('/assets/js/setup-code.js'), 'attr') ?>"></script>
<?= $this->endSection() ?>
