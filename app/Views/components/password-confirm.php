<?php /** The password asked for before a change that needs it. Variables: $prefix, unique on the page. */ ?>
<div class="mb-3">
    <label class="form-label" for="<?= esc($prefix, 'attr') ?>-password"><?= esc(lang('App.form.password')) ?></label>
    <input class="form-control" id="<?= esc($prefix, 'attr') ?>-password" name="password" type="password"
           maxlength="255" required autocomplete="current-password">
</div>
