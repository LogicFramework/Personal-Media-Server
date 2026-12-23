<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('components/password-confirm', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<?php $base = '/admin/users/' . (int) $user->id ?>
<?php $demo = \App\Support\Demo::on() ?>
<a class="pms-back" href="/admin/users"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Admin.users.title')) ?></a>
<div class="pms-page-head">
    <span class="pms-symbol"><?= icon('users') ?></span>
    <h1 class="h3 mb-0 text-break" dir="auto"><?= esc((string) $user->username) ?></h1>
    <span class="pms-tag"><?= esc(lang($isAdmin ? 'Admin.users.roles.admin' : 'Admin.users.roles.member')) ?></span>
    <?php if ($user->isBanned()): ?>
        <span class="pms-tag pms-tag-warning"><?= esc(lang('Admin.users.disabledTag')) ?></span>
    <?php endif ?>
</div>

<div class="row g-3 align-items-start">
<div class="col-lg-6">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.users.identity')) ?></h2>
        <p class="mb-1 text-break" dir="auto"><strong><?= esc($identity->name) ?></strong></p>
        <p class="small text-body-secondary mb-0"><?= esc($demo ? '' : (string) ($access['email'] ?? '')) ?></p>
    </section>

    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Identity.devices.title')) ?></h2>
        <?php if ($demo): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('App.demo.notShown')) ?></p>
        <?php else: ?>
            <?= view('Modules\Identity\Views\devices', [
                'devices'  => $devices,
                'base'     => $base,
                'password' => static fn (int $id): string => $password('device-' . $id),
            ], ['saveData' => false]) ?>
        <?php endif ?>
    </section>

    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.users.libraries')) ?></h2>
        <?php if ($libraries === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Admin.users.noLibraries')) ?></p>
        <?php endif ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($libraries as $library): ?>
                <li class="list-group-item px-0"><a class="text-break" href="/libraries/<?= $library->id ?>" dir="auto"><?= esc($library->name) ?></a></li>
            <?php endforeach ?>
        </ul>
    </section>
</div>

<div class="col-lg-6">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.users.setPassword')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('Admin.users.passwordHelp')) ?></p>
        <form method="post" action="<?= $base ?>/password">
            <?= csrf_field() ?>
            <?= view('Modules\Admin\Views\new_password', ['prefix' => 'reset'], ['saveData' => false]) ?>
            <?= $password('reset') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.users.setPassword')) ?></button>
        </form>
    </section>

    <?php if ($isSelf): ?>
        <p class="text-body-secondary"><?= esc(lang('Admin.users.selfHelp')) ?></p>
    <?php else: ?>
        <section class="pms-panel mb-3">
            <h2 class="h5"><?= esc(lang('Admin.users.role')) ?></h2>
            <p class="text-body-secondary"><?= esc(lang('Admin.users.roleHelp')) ?></p>
            <form method="post" action="<?= $base ?>/role">
                <?= csrf_field() ?>
                <label class="form-label visually-hidden" for="role"><?= esc(lang('Admin.users.role')) ?></label>
                <select class="form-select mb-3" id="role" name="role">
                    <option value="member" <?= $isAdmin ? '' : 'selected' ?>><?= esc(lang('Admin.users.roles.member')) ?></option>
                    <option value="admin" <?= $isAdmin ? 'selected' : '' ?>><?= esc(lang('Admin.users.roles.admin')) ?></option>
                </select>
                <?= $password('role') ?>
                <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.users.saveRole')) ?></button>
            </form>
        </section>

        <?php if ($twoFactor): ?>
            <section class="pms-panel mb-3">
                <h2 class="h5"><?= esc(lang('Admin.users.twoFactor')) ?></h2>
                <p class="text-body-secondary"><?= esc(lang('Admin.users.twoFactorHelp')) ?></p>
                <form method="post" action="<?= $base ?>/two-factor/disable">
                    <?= csrf_field() ?>
                    <?= view('components/password-confirm', ['prefix' => 'two-factor'], ['saveData' => false]) ?>
                    <button class="btn btn-outline-danger" type="submit"><?= esc(lang('Admin.users.twoFactorDisable')) ?></button>
                </form>
            </section>
        <?php endif ?>

        <section class="pms-panel mb-3">
            <h2 class="h5"><?= esc(lang('Admin.users.access')) ?></h2>
            <p class="text-body-secondary"><?= esc(lang($user->isBanned() ? 'Admin.users.enableHelp' : 'Admin.users.disableHelp')) ?></p>
            <form method="post" action="<?= $base ?>/<?= $user->isBanned() ? 'enable' : 'disable' ?>">
                <?= csrf_field() ?>
                <?= $password('access') ?>
                <button class="btn <?= $user->isBanned() ? 'btn-primary' : 'btn-danger' ?>" type="submit"><?= esc(lang($user->isBanned() ? 'Admin.users.enable' : 'Admin.users.disable')) ?></button>
            </form>
        </section>

        <details class="pms-panel pms-danger mb-3">
            <summary class="text-danger"><?= esc(lang('Admin.users.delete')) ?></summary>
            <form method="post" action="<?= $base ?>/delete" class="mt-3">
                <?= csrf_field() ?>
                <p><?= esc(lang('Admin.users.deleteWarning')) ?></p>
                <?= $password('delete') ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="confirm-delete" required>
                    <label class="form-check-label" for="confirm-delete"><?= esc(lang('Admin.users.deleteConfirm')) ?></label>
                </div>
                <button class="btn btn-danger" type="submit"><?= esc(lang('Admin.users.delete')) ?></button>
            </form>
        </details>
    <?php endif ?>
</div>
</div>
<?= $this->endSection() ?>
