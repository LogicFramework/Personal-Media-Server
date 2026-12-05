<div class="mb-3">
    <label class="form-label" for="<?= esc($prefix, 'attr') ?>-new-password"><?= esc(lang('Admin.users.newPassword')) ?></label>
    <input class="form-control" id="<?= esc($prefix, 'attr') ?>-new-password" name="new_password" type="password"
           minlength="10" maxlength="255" required autocomplete="new-password">
</div>
<div class="mb-3">
    <label class="form-label" for="<?= esc($prefix, 'attr') ?>-new-password-again"><?= esc(lang('Admin.users.newPasswordAgain')) ?></label>
    <input class="form-control" id="<?= esc($prefix, 'attr') ?>-new-password-again" name="new_password_again" type="password"
           minlength="10" maxlength="255" required autocomplete="new-password">
</div>
