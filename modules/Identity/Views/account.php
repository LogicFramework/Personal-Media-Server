<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel">
    <h1 class="h3 mb-1"><?= esc(lang('Identity.account.title')) ?></h1>
    <p class="text-body-secondary text-break" dir="auto"><?= esc((string) auth()->user()->username) ?></p>
    <h2 class="h5"><?= esc(lang('Identity.account.changePassword')) ?></h2>
    <p class="text-body-secondary" id="password-help"><?= esc(lang('Identity.account.passwordHelp')) ?></p>
    <form method="post" action="/account/password">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="current_password"><?= esc(lang('Identity.account.currentPassword')) ?></label>
            <input class="form-control" id="current_password" name="current_password" type="password" maxlength="255" required
                   autocomplete="current-password">
        </div>
        <div class="mb-3">
            <label class="form-label" for="new_password"><?= esc(lang('Identity.account.newPassword')) ?></label>
            <input class="form-control" id="new_password" name="new_password" type="password" minlength="10" maxlength="255" required
                   autocomplete="new-password" aria-describedby="password-help">
        </div>
        <div class="mb-3">
            <label class="form-label" for="new_password_again"><?= esc(lang('Identity.account.newPasswordAgain')) ?></label>
            <input class="form-control" id="new_password_again" name="new_password_again" type="password" minlength="10" maxlength="255" required
                   autocomplete="new-password">
        </div>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Identity.account.changePassword')) ?></button>
    </form>
</div>
<section class="pms-narrow pms-panel mt-3">
    <h2 class="h5"><?= esc(lang('Identity.devices.title')) ?></h2>
    <p><a href="/pair"><?= esc(lang('Identity.devices.connect')) ?></a></p>
    <?= view('Modules\Identity\Views\devices', [
        'devices'  => $devices,
        'base'     => '/account',
        'password' => static fn (int $id): string => '',
    ], ['saveData' => false]) ?>
</section>
<?= $this->endSection() ?>
