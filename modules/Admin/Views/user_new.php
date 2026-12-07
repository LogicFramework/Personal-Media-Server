<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<h1 class="h3"><?= esc(lang('Admin.users.add')) ?></h1>
<section class="pms-panel col-lg-6">
    <form method="post" action="/admin/users">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="username"><?= esc(lang('Identity.login.username')) ?></label>
            <input class="form-control" id="username" name="username" type="text" maxlength="30" required
                   autocomplete="off" autocapitalize="none" value="<?= esc((string) session('old_username'), 'attr') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="role"><?= esc(lang('Admin.users.role')) ?></label>
            <select class="form-select" id="role" name="role">
                <option value="member"><?= esc(lang('Admin.users.roles.member')) ?></option>
                <option value="admin"><?= esc(lang('Admin.users.roles.admin')) ?></option>
            </select>
        </div>
        <?= view('Modules\Admin\Views\new_password', ['prefix' => 'new'], ['saveData' => false]) ?>
        <?= $password('create') ?>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.users.create')) ?></button>
    </form>
</section>
<?= $this->endSection() ?>
