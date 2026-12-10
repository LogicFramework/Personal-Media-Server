<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<?php $base = '/admin/users/' . (int) $user->id ?>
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
        <h2 class="h5"><?= esc(lang('Admin.users.profiles')) ?></h2>
        <?php if ($profiles === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Admin.users.noProfiles')) ?></p>
        <?php endif ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($profiles as $profile): ?>
                <li class="list-group-item px-0">
                    <strong class="d-block text-break" dir="auto"><?= esc($profile->name) ?></strong>
                    <details>
                        <summary class="small"><?= esc(lang('Admin.users.renameProfile')) ?></summary>
                        <form method="post" action="<?= $base ?>/profiles/<?= $profile->id ?>/rename" class="mt-2">
                            <?= csrf_field() ?>
                            <label class="form-label" for="rename-<?= $profile->id ?>"><?= esc(lang('Identity.profiles.name')) ?></label>
                            <input class="form-control mb-2" id="rename-<?= $profile->id ?>" name="name" type="text" maxlength="30" required dir="auto"
                                   autocomplete="off" value="<?= esc($profile->name, 'attr') ?>">
                            <?= $password('rename-' . $profile->id) ?>
                            <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Admin.users.renameProfile')) ?></button>
                        </form>
                    </details>
                    <?php if ($profile->hasPin()): ?>
                        <span class="d-block small text-body-secondary"><?= esc(lang('Identity.profiles.locked')) ?></span>
                        <details>
                            <summary class="small"><?= esc(lang('Admin.users.removePin')) ?></summary>
                            <form method="post" action="<?= $base ?>/profiles/<?= $profile->id ?>/remove-pin" class="mt-2">
                                <?= csrf_field() ?>
                                <?= $password('pin-' . $profile->id) ?>
                                <button class="btn btn-sm btn-danger" type="submit"><?= esc(lang('Admin.users.removePin')) ?></button>
                            </form>
                        </details>
                    <?php endif ?>
                    <details>
                        <summary class="small text-danger"><?= esc(lang('Identity.profiles.delete')) ?></summary>
                        <form method="post" action="<?= $base ?>/profiles/<?= $profile->id ?>/delete" class="mt-2">
                            <?= csrf_field() ?>
                            <p class="small"><?= esc(lang('Identity.profiles.deleteWarning')) ?></p>
                            <?= $password('profile-' . $profile->id) ?>
                            <button class="btn btn-sm btn-danger" type="submit"><?= esc(lang('Identity.profiles.delete')) ?></button>
                        </form>
                    </details>
                </li>
            <?php endforeach ?>
        </ul>
        <details class="mt-3">
            <summary><?= esc(lang('Identity.profiles.add')) ?></summary>
            <form method="post" action="<?= $base ?>/profiles" class="mt-2">
                <?= csrf_field() ?>
                <label class="form-label" for="profile-name"><?= esc(lang('Identity.profiles.name')) ?></label>
                <input class="form-control mb-2" id="profile-name" name="name" type="text" maxlength="30" required dir="auto" autocomplete="off">
                <label class="form-label" for="profile-avatar"><?= esc(lang('Identity.profiles.avatar')) ?></label>
                <select class="form-select mb-2" id="profile-avatar" name="avatar">
                    <?php foreach ($avatars as $avatar): ?>
                        <option value="<?= esc($avatar, 'attr') ?>"><?= esc(lang('Identity.profiles.avatars.' . $avatar)) ?></option>
                    <?php endforeach ?>
                </select>
                <?= $password('new-profile') ?>
                <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Identity.profiles.create')) ?></button>
            </form>
        </details>
    </section>

    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Identity.devices.title')) ?></h2>
        <?= view('Modules\Identity\Views\devices', [
            'devices'  => $devices,
            'base'     => $base,
            'password' => static fn (int $id): string => $password('device-' . $id),
        ], ['saveData' => false]) ?>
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
