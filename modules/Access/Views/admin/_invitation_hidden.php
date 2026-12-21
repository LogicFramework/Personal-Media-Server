<?php
/** The values of the invitation form, carried to the next step. @var \Modules\Access\Controllers\Admin\InvitationForm $form */
$v = $form->values;
foreach (['kind', 'email', 'label', 'access', 'expiry', 'uses', 'uses_custom', 'access_end', 'max_streams', 'max_devices', 'max_height', 'max_age'] as $name): ?>
    <input type="hidden" name="<?= $name ?>" value="<?= esc((string) $v[$name], 'attr') ?>">
<?php endforeach ?>
<?php foreach (['allow_transcoding', 'allow_download', 'allow_unrated'] as $name): ?>
    <?php if (! empty($v[$name])): ?><input type="hidden" name="<?= $name ?>" value="1"><?php endif ?>
<?php endforeach ?>
<?php foreach ($v['libraries'] as $id): ?>
    <input type="hidden" name="libraries[]" value="<?= (int) $id ?>">
<?php endforeach ?>
<?php foreach ($v['picks'] as $pick): ?>
    <input type="hidden" name="picks[]" value="<?= esc((string) $pick, 'attr') ?>">
<?php endforeach ?>
