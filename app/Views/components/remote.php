<?php
/** Mini bar and full-screen remote. Interface only: nothing is sent to a device yet. */
$toggle = 'data-toggle-play aria-label="' . esc(lang('Preview.remote.pause'), 'attr') . '"'
    . ' data-label-play="' . esc(lang('Preview.remote.play'), 'attr') . '"'
    . ' data-label-pause="' . esc(lang('Preview.remote.pause'), 'attr') . '"';
?>
<div class="pms-minibar" data-minibar hidden>
    <button type="button" class="btn pms-minibar-open" data-bs-toggle="offcanvas" data-bs-target="#remote" aria-controls="remote">
        <?= icon('cast') ?>
        <span class="pms-minibar-text">
            <span class="d-block text-truncate fw-semibold" data-now dir="auto"></span>
            <span class="d-block small text-body-secondary text-truncate"><?= esc(lang('Preview.remote.onTv')) ?></span>
        </span>
    </button>
    <button type="button" class="btn btn-quiet" <?= $toggle ?>>
        <span data-when="playing"><?= icon('pause') ?></span><span data-when="paused" hidden><?= icon('play') ?></span>
    </button>
</div>
<div class="offcanvas offcanvas-bottom pms-remote" tabindex="-1" id="remote" aria-labelledby="remote-title">
    <div class="offcanvas-header justify-content-between">
        <h2 class="offcanvas-title h6" id="remote-title"><?= esc(lang('Preview.remote.title')) ?></h2>
        <button type="button" class="btn btn-quiet" data-bs-dismiss="offcanvas" aria-label="<?= esc(lang('Preview.remote.close'), 'attr') ?>"><?= icon('close') ?></button>
    </div>
    <div class="offcanvas-body">
        <div class="pms-art pms-art-1" data-now-art><?= icon('movie') ?></div>
        <p class="h5 mb-0" data-now dir="auto"></p>
        <div>
            <label class="visually-hidden" for="remote-position"><?= esc(lang('Preview.remote.position')) ?></label>
            <input class="form-range" type="range" id="remote-position" min="0" max="100" value="0">
        </div>
        <div class="pms-transport" dir="ltr">
            <button type="button" class="btn btn-quiet" data-seek="-10" aria-label="<?= esc(lang('Preview.remote.back'), 'attr') ?>"><?= icon('back') ?></button>
            <button type="button" class="btn btn-primary" <?= $toggle ?>>
                <span data-when="playing"><?= icon('pause') ?></span><span data-when="paused" hidden><?= icon('play') ?></span>
            </button>
            <button type="button" class="btn btn-quiet" data-seek="10" aria-label="<?= esc(lang('Preview.remote.forward'), 'attr') ?>"><?= icon('forward') ?></button>
        </div>
        <div>
            <label class="form-label" for="remote-volume"><?= esc(lang('Preview.remote.volume')) ?></label>
            <input class="form-range" type="range" id="remote-volume" min="0" max="100" value="60">
        </div>
        <div class="pms-actions text-start">
            <div>
                <label class="form-label" for="remote-audio"><?= esc(lang('Preview.audio')) ?></label>
                <select class="form-select" id="remote-audio"><option><?= esc(lang('Preview.languages.en')) ?></option></select>
            </div>
            <div>
                <label class="form-label" for="remote-subtitles"><?= esc(lang('Preview.subtitles')) ?></label>
                <select class="form-select" id="remote-subtitles">
                    <option><?= esc(lang('Preview.off')) ?></option>
                    <option><?= esc(lang('Preview.languages.ro')) ?></option>
                </select>
            </div>
        </div>
        <button type="button" class="btn btn-outline-primary" data-stop data-bs-dismiss="offcanvas"><?= icon('stop') ?><?= esc(lang('Preview.remote.stop')) ?></button>
    </div>
</div>
