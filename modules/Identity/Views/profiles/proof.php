<fieldset class="border rounded p-3 mb-3">
    <legend class="float-none w-auto fs-6 px-1"><?= esc(lang('Identity.profiles.proof')) ?></legend>
    <p class="form-text mt-0"><?= esc(lang('Identity.profiles.proofHelp')) ?></p>
    <label class="form-label" for="<?= esc($prefix, 'attr') ?>-current-pin"><?= esc(lang('Identity.profiles.currentPin')) ?></label>
    <input class="form-control mb-2" id="<?= esc($prefix, 'attr') ?>-current-pin" name="current_pin" type="password"
           inputmode="numeric" maxlength="8" autocomplete="off">
    <label class="form-label" for="<?= esc($prefix, 'attr') ?>-password"><?= esc(lang('Identity.profiles.password')) ?></label>
    <input class="form-control" id="<?= esc($prefix, 'attr') ?>-password" name="password" type="password"
           maxlength="255" autocomplete="current-password">
</fieldset>
