<?php
/**
 * Limits of a member, shared by the invitation form and the member page.
 *
 * @var array<string, mixed> $values  max_streams, max_devices, max_height, allow_transcoding, allow_download, max_age, allow_unrated
 * @var list<int>            $heights
 * @var list<int>            $ages    the maximum ages offered
 * @var string               $prefix  unique on the page
 */
$p = esc($prefix, 'attr');
?>
<div class="row g-3">
    <div class="col-sm-4">
        <label class="form-label" for="<?= $p ?>-streams"><?= esc(lang('AccessAdmin.limits.streams')) ?></label>
        <input class="form-control" id="<?= $p ?>-streams" name="max_streams" type="number" inputmode="numeric" min="1" max="999"
               value="<?= esc((string) $values['max_streams'], 'attr') ?>" aria-describedby="<?= $p ?>-streams-help">
        <div class="form-text" id="<?= $p ?>-streams-help"><?= esc(lang('AccessAdmin.limits.streamsHelp')) ?></div>
    </div>
    <div class="col-sm-4">
        <label class="form-label" for="<?= $p ?>-devices"><?= esc(lang('AccessAdmin.limits.devices')) ?></label>
        <input class="form-control" id="<?= $p ?>-devices" name="max_devices" type="number" inputmode="numeric" min="1" max="999"
               value="<?= esc((string) $values['max_devices'], 'attr') ?>" aria-describedby="<?= $p ?>-devices-help">
        <div class="form-text" id="<?= $p ?>-devices-help"><?= esc(lang('AccessAdmin.limits.devicesHelp')) ?></div>
    </div>
    <div class="col-sm-4">
        <label class="form-label" for="<?= $p ?>-height"><?= esc(lang('AccessAdmin.limits.height')) ?></label>
        <select class="form-select" id="<?= $p ?>-height" name="max_height" aria-describedby="<?= $p ?>-height-help">
            <option value=""><?= esc(lang('AccessAdmin.limits.unlimited')) ?></option>
            <?php foreach ($heights as $h): ?>
                <option value="<?= $h ?>"<?= (string) $values['max_height'] === (string) $h ? ' selected' : '' ?>><?= $h ?>p</option>
            <?php endforeach ?>
        </select>
        <div class="form-text" id="<?= $p ?>-height-help"><?= esc(lang('AccessAdmin.limits.heightHelp')) ?></div>
    </div>
</div>
<div class="row g-3 mt-0">
    <div class="col-sm-4">
        <label class="form-label" for="<?= $p ?>-age"><?= esc(lang('AccessAdmin.limits.age')) ?></label>
        <select class="form-select" id="<?= $p ?>-age" name="max_age" aria-describedby="<?= $p ?>-age-help">
            <option value=""><?= esc(lang('AccessAdmin.limits.unlimited')) ?></option>
            <?php foreach ($ages as $age): ?>
                <option value="<?= $age ?>"<?= (string) $values['max_age'] === (string) $age ? ' selected' : '' ?>><?= esc(lang('AccessAdmin.limits.ageOption', [$age])) ?></option>
            <?php endforeach ?>
        </select>
        <div class="form-text" id="<?= $p ?>-age-help"><?= esc(lang('AccessAdmin.limits.ageHelp')) ?></div>
    </div>
    <div class="col-sm-8 d-flex align-items-sm-end">
        <div class="form-check">
            <input class="form-check-input" type="checkbox" id="<?= $p ?>-unrated" name="allow_unrated" value="1"
                   aria-describedby="<?= $p ?>-unrated-help"<?= ! empty($values['allow_unrated']) ? ' checked' : '' ?>>
            <label class="form-check-label" for="<?= $p ?>-unrated"><?= esc(lang('AccessAdmin.limits.unrated')) ?></label>
            <div class="form-text" id="<?= $p ?>-unrated-help"><?= esc(lang('AccessAdmin.limits.unratedHelp')) ?></div>
        </div>
    </div>
</div>
<div class="form-check mt-3">
    <input class="form-check-input" type="checkbox" id="<?= $p ?>-transcoding" name="allow_transcoding" value="1"
           aria-describedby="<?= $p ?>-transcoding-help"<?= ! empty($values['allow_transcoding']) ? ' checked' : '' ?>>
    <label class="form-check-label" for="<?= $p ?>-transcoding"><?= esc(lang('AccessAdmin.limits.transcoding')) ?></label>
    <div class="form-text" id="<?= $p ?>-transcoding-help"><?= esc(lang('AccessAdmin.limits.transcodingHelp')) ?></div>
</div>
<div class="form-check mt-3">
    <input class="form-check-input" type="checkbox" id="<?= $p ?>-download" name="allow_download" value="1"
           aria-describedby="<?= $p ?>-download-help"<?= ! empty($values['allow_download']) ? ' checked' : '' ?>>
    <label class="form-check-label" for="<?= $p ?>-download"><?= esc(lang('AccessAdmin.limits.download')) ?></label>
    <div class="form-text" id="<?= $p ?>-download-help"><?= esc(lang('AccessAdmin.limits.downloadHelp')) ?></div>
</div>
