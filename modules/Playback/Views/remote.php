<?php
/** /remote: the phone controls a player of the same account. Variables: $strings (JSON). */
$t = static fn (string $key): string => esc(lang('Playback.remote.' . $key));
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-remote" data-phone-remote data-strings="<?= esc($strings, 'attr') ?>">
    <h1 class="h4"><?= $t('title') ?></h1>
    <p class="text-body-secondary small"><?= $t('intro') ?></p>

    <p class="alert alert-warning" role="status" data-note hidden></p>

    <div class="pms-panel" data-empty>
        <p class="mb-1"><?= $t('none') ?></p>
        <p class="small text-body-secondary mb-0"><?= $t('noneHelp') ?></p>
    </div>

    <div class="list-group mb-3" data-players hidden aria-label="<?= esc(lang('Playback.remote.choose'), 'attr') ?>"></div>

    <section class="pms-panel pms-remote-panel" data-panel hidden aria-labelledby="remote-title">
        <h2 class="h5 text-break mb-1" id="remote-title" dir="auto" data-title></h2>
        <p class="small text-warning mb-2" role="status" data-state hidden></p>

        <input type="range" class="form-range" data-timeline min="0" max="0" step="1" value="0" dir="ltr" aria-label="<?= esc(lang('Playback.remote.position'), 'attr') ?>">
        <p class="pms-time small text-body-secondary mb-3" data-time dir="ltr"></p>

        <div class="pms-remote-buttons">
            <button type="button" class="btn btn-quiet pms-remote-button" data-command="skip" data-value="-10" aria-label="<?= esc(lang('Playback.remote.back'), 'attr') ?>"><?= icon('back') ?><span>10</span></button>
            <button type="button" class="btn btn-primary pms-remote-button pms-remote-main" data-toggle data-command="play">
                <span data-when="play"><?= icon('play') ?></span><span data-when="pause" hidden><?= icon('pause') ?></span>
            </button>
            <button type="button" class="btn btn-quiet pms-remote-button" data-command="skip" data-value="30" aria-label="<?= esc(lang('Playback.remote.forward'), 'attr') ?>"><?= icon('forward') ?><span>30</span></button>
        </div>

        <div class="d-grid gap-2 mt-3">
            <button type="button" class="btn btn-light btn-lg" data-marker data-command="skip_marker" hidden></button>
            <button type="button" class="btn btn-quiet btn-lg" data-next data-command="next" hidden><?= icon('skip-end') ?><?= $t('next') ?></button>
        </div>

        <div class="row g-2 mt-2">
            <div class="col-12 col-sm-6" data-choice>
                <label class="form-label small" for="remote-audio"><?= $t('audio') ?></label>
                <select class="form-select form-select-lg" id="remote-audio" data-audio></select>
            </div>
            <div class="col-12 col-sm-6" data-choice>
                <label class="form-label small" for="remote-subtitles"><?= $t('subtitles') ?></label>
                <select class="form-select form-select-lg" id="remote-subtitles" data-subtitles></select>
            </div>
        </div>
    </section>
</div>
<?= $this->endSection() ?>
