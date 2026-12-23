<?php
/**
 * The web player. Variables: $name, $fileId, $back (url and label), $audioIndex and
 * $subtitleId (the preferred tracks, or null), $startMs, $titleId, $nextPartFileId,
 * $previous and $next (the episodes either side: fileId and label, or null), $cover (address of
 * the picture shown while the stream is prepared, or null), $cast (null when casting
 * is switched off, else problem (why it cannot work, or null) and baseUrl), $party (the code of the
 * watch party the page plays in, or null).
 */
$t       = static fn (string $key): string => esc(lang('Playback.player.' . $key));
$attr    = static fn (string $key): string => esc(lang('Playback.player.' . $key), 'attr');
$strings = json_encode(lang('Playback.player'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
// A button with two states: its icons and labels are switched by the script.
$switch = static fn (string $off, string $on, string $offLabel, string $onLabel): string => sprintf(
    'aria-label="%1$s" title="%1$s" data-label-off="%1$s" data-label-on="%2$s"><span data-when="off">%3$s</span><span data-when="on" hidden>%4$s</span>',
    $attr($offLabel),
    $attr($onLabel),
    icon($off),
    icon($on),
);
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-player" data-player data-file="<?= $fileId ?>" data-start-ms="<?= $startMs ?>"
     data-title="<?= $titleId ?>" data-next-part="<?= $nextPartFileId ?>"
     data-audio-index="<?= $audioIndex ?>" data-subtitle-id="<?= $subtitleId ?>" data-night-audio="<?= $nightAudio ? '1' : '0' ?>"
     <?php if ($party !== null): ?>data-party="<?= esc($party, 'attr') ?>"<?php endif ?>
     data-hls="/assets/vendor/hls.js/hls.min.js" data-jassub="/assets/vendor/jassub/dist/jassub.js" data-strings="<?= esc($strings, 'attr') ?>"
     <?php if ($cast !== null && $cast['problem'] === null): ?>data-cast-sdk="<?= esc(\Modules\Playback\Services\Cast\CastSupport::SDK_URL, 'attr') ?>" data-cast-base="<?= esc($cast['baseUrl'], 'attr') ?>"<?php endif ?>>
    <a class="pms-back" data-back href="<?= esc($back['url']) ?>"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc($back['label']) ?></a>
    <h1 class="h5 text-break" dir="auto"><?= esc($name) ?></h1>
    <?php if ($cast !== null && $cast['problem'] !== null): ?>
        <p class="small text-body-secondary" data-cast-problem><?= esc(lang('Playback.player.cast.problem.' . $cast['problem'])) ?></p>
    <?php elseif ($cast !== null): ?>
        <?php // Google's button: the framework draws it and hides it while no device is found.?>
        <div class="pms-cast-bar">
            <google-cast-launcher></google-cast-launcher>
            <button type="button" class="btn btn-primary" data-cast-load hidden><?= esc(lang('Playback.player.cast.load')) ?></button>
            <p class="small text-body-secondary mb-0" role="status" data-cast-note hidden></p>
        </div>
    <?php endif ?>
    <noscript><p class="alert alert-secondary"><?= $t('script') ?></p></noscript>

    <div class="pms-stage" data-stage>
        <div class="pms-screen">
            <video data-video playsinline preload="metadata" tabindex="0" aria-label="<?= esc($name, 'attr') ?>"></video>
            <?php if ($cover !== null): ?>
                <img class="pms-cover" data-cover src="<?= esc($cover, 'attr') ?>" alt="" hidden decoding="async">
            <?php endif ?>
            <div class="pms-overlay">
                <p class="pms-message" role="status" data-status hidden><span class="pms-spinner" data-spinner aria-hidden="true" hidden></span><span data-status-text></span></p>
                <button type="button" class="btn btn-primary pms-big-play" data-play data-big-play hidden
                        aria-label="<?= $attr('play') ?>"><?= icon('play') ?></button>
                <div data-failure hidden>
                    <p class="pms-message mb-2" role="alert" data-failure-text></p>
                    <button type="button" class="btn btn-primary" data-retry><?= $t('retry') ?></button>
                    <button type="button" class="btn btn-quiet" data-convert hidden><?= $t('convert') ?></button>
                </div>
                <button type="button" class="btn btn-light pms-skip-marker" data-skip-marker hidden></button>
                <div class="pms-next" role="group" aria-labelledby="player-next-heading" data-next hidden>
                    <p class="small mb-1" id="player-next-heading" role="status" data-next-heading></p>
                    <p class="fw-semibold text-break mb-1" dir="auto" data-next-name></p>
                    <p class="small mb-2" data-next-countdown></p>
                    <button type="button" class="btn btn-primary" data-next-play><?= $t('playNow') ?></button>
                    <button type="button" class="btn btn-quiet" data-next-cancel><?= $t('cancel') ?></button>
                </div>
            </div>
        </div>
        <div class="pms-controls">
            <div class="pms-timeline">
                <?php // The frame at the place being looked for; filled in by the player when the file has them. ?>
                <div class="pms-thumb" data-thumb hidden aria-hidden="true">
                    <div class="pms-thumb-frame" data-thumb-frame></div>
                    <span class="pms-thumb-time" data-thumb-time dir="ltr"></span>
                </div>
                <input type="range" class="form-range" data-timeline min="0" max="0" step="1" value="0" dir="ltr" aria-label="<?= $attr('position') ?>">
            </div>
            <div class="pms-control-row">
                <?php if ($previous !== null): ?>
                    <a class="btn btn-quiet" href="/play/<?= $previous['fileId'] ?>" rel="prev" data-episode-link
                       aria-label="<?= esc(lang('Playback.player.previousEpisode') . ': ' . $previous['label'], 'attr') ?>"
                       title="<?= esc(lang('Playback.player.previousEpisode') . ': ' . $previous['label'], 'attr') ?>"><span class="pms-flip d-inline-flex"><?= icon('skip-start') ?></span></a>
                <?php endif ?>
                <button type="button" class="btn btn-primary" data-play <?= $switch('play', 'pause', 'play', 'pause') ?></button>
                <button type="button" class="btn btn-quiet pms-skip-button" data-skip="-10" aria-label="<?= $attr('rewind') ?>" title="<?= $attr('rewind') ?>"><?= icon('back') ?></button>
                <button type="button" class="btn btn-quiet pms-skip-button" data-skip="10" aria-label="<?= $attr('forward') ?>" title="<?= $attr('forward') ?>"><?= icon('forward') ?></button>
                <?php if ($next !== null): ?>
                    <a class="btn btn-quiet" href="/play/<?= $next['fileId'] ?>" rel="next" data-episode-link
                       aria-label="<?= esc(lang('Playback.player.nextEpisode') . ': ' . $next['label'], 'attr') ?>"
                       title="<?= esc(lang('Playback.player.nextEpisode') . ': ' . $next['label'], 'attr') ?>"><span class="pms-flip d-inline-flex"><?= icon('skip-end') ?></span></a>
                <?php endif ?>
                <span class="pms-time small" data-time dir="ltr"></span>
                <button type="button" class="btn btn-quiet ms-auto" data-mute <?= $switch('volume', 'volume-off', 'mute', 'unmute') ?></button>
                <input type="range" class="form-range pms-volume d-none d-sm-block" data-volume min="0" max="1" step="0.05" value="1" aria-label="<?= $attr('volume') ?>">
                <?php // Shown by the script where night mode can work (not while casting). ?>
                <button type="button" class="btn btn-quiet" data-night hidden aria-pressed="false"
                        aria-label="<?= $attr('night') ?>" title="<?= $attr('nightHelp') ?>"><?= icon('night') ?></button>
                <button type="button" class="btn btn-quiet" data-pip hidden <?= $switch('pip', 'pip-exit', 'pip', 'exitPip') ?></button>
                <button type="button" class="btn btn-quiet" data-fullscreen <?= $switch('fullscreen', 'fullscreen-exit', 'fullscreen', 'exitFullscreen') ?></button>
            </div>
            <div class="pms-menus">
                <?php // Shown once the stream names its tracks; with one choice or none the menu is a line of text (data-fixed). ?>
                <div class="pms-menu" data-audio-menu hidden>
                    <label for="player-audio"><?= $t('audio') ?></label>
                    <select class="form-select" id="player-audio" data-audio disabled></select>
                    <span class="pms-menu-value" data-audio-value dir="auto"></span>
                </div>
                <?php // Hidden while the file has no subtitles: the search below is then the way to one. ?>
                <div class="pms-menu" data-subtitle-menu hidden>
                    <label for="player-subtitles"><?= $t('subtitles') ?></label>
                    <select class="form-select" id="player-subtitles" data-subtitles disabled></select>
                    <?php // Shown by the script for an ASS/SSA subtitle where the browser can draw it. ?>
                    <div class="form-check form-switch mt-1 mb-0" data-styled-option hidden>
                        <input class="form-check-input" type="checkbox" role="switch" id="player-styled" data-styled checked>
                        <label class="form-check-label small" for="player-styled" title="<?= $attr('styledHelp') ?>"><?= $t('styled') ?></label>
                    </div>
                </div>
                <div>
                    <label for="player-speed"><?= $t('speed') ?></label>
                    <select class="form-select" id="player-speed" data-speed dir="ltr">
                        <?php foreach (['0.5', '0.75', '1', '1.25', '1.5', '1.75', '2'] as $speed): ?>
                            <option value="<?= $speed ?>"<?= $speed === '1' ? ' selected' : '' ?>><?= $speed ?>&times;</option>
                        <?php endforeach ?>
                    </select>
                </div>
                <div data-delay hidden>
                    <span class="d-block small text-body-secondary"><?= $t('delay') ?></span>
                    <div class="pms-control-row">
                        <button type="button" class="btn btn-quiet" data-delay-step="-1" aria-label="<?= $attr('earlier') ?>" title="<?= $attr('earlier') ?>">&minus;</button>
                        <span class="pms-time" data-delay-value dir="ltr" aria-live="polite"></span>
                        <button type="button" class="btn btn-quiet" data-delay-step="1" aria-label="<?= $attr('later') ?>" title="<?= $attr('later') ?>">+</button>
                    </div>
                </div>
            </div>
            <div class="mt-2">
                <?= view('Modules\Subtitles\Views\finder', ['fileId' => $fileId, 'auto' => ! \App\Support\Demo::on()], ['saveData' => false]) ?>
            </div>
            <p class="small text-body-secondary mb-0 mt-2" role="status" data-notice hidden></p>
        </div>
        <?php if ($cast !== null && $cast['problem'] === null): ?>
            <?php // The remote view: takes the place of the controls while the television plays this file.?>
            <div class="pms-controls" data-cast-controls hidden>
                <input type="range" class="form-range" data-cast-timeline min="0" max="0" step="1" value="0" dir="ltr" aria-label="<?= $attr('position') ?>">
                <div class="pms-control-row">
                    <button type="button" class="btn btn-primary" data-cast-play <?= $switch('play', 'pause', 'play', 'pause') ?></button>
                    <button type="button" class="btn btn-quiet" data-cast-skip="-10" aria-label="<?= $attr('rewind') ?>" title="<?= $attr('rewind') ?>"><?= icon('back') ?></button>
                    <button type="button" class="btn btn-quiet" data-cast-skip="10" aria-label="<?= $attr('forward') ?>" title="<?= $attr('forward') ?>"><?= icon('forward') ?></button>
                    <span class="pms-time small" data-cast-time dir="ltr"></span>
                    <button type="button" class="btn btn-quiet ms-auto" data-cast-mute <?= $switch('volume', 'volume-off', 'mute', 'unmute') ?></button>
                    <input type="range" class="form-range pms-volume" data-cast-volume min="0" max="1" step="0.05" value="1" aria-label="<?= $attr('volume') ?>">
                    <button type="button" class="btn btn-quiet" data-cast-stop><?= esc(lang('Playback.player.cast.stop')) ?></button>
                </div>
                <div class="pms-menus">
                    <div>
                        <label for="cast-audio"><?= $t('audio') ?></label>
                        <select class="form-select" id="cast-audio" data-cast-audio disabled></select>
                    </div>
                    <div>
                        <label for="cast-subtitles"><?= $t('subtitles') ?></label>
                        <select class="form-select" id="cast-subtitles" data-cast-subtitles disabled></select>
                    </div>
                </div>
            </div>
        <?php endif ?>
    </div>

    <?php // Watching together: one place and one play or pause for everyone in the party, each with their own stream. ?>
    <?php if (! \App\Support\Demo::on()): ?>
    <div class="pms-party mt-3" data-party-panel>
        <?php if ($party === null): ?>
            <button type="button" class="btn btn-sm btn-quiet" data-party-start><?= icon('users') ?><?= esc(lang('Playback.player.party.start')) ?></button>
        <?php else: ?>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <strong><?= icon('users') ?> <?= esc(lang('Playback.player.party.title')) ?></strong>
                <span class="small text-body-secondary" data-party-members dir="auto"></span>
                <span class="ms-auto d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-quiet" data-party-copy data-url="/party/<?= esc($party, 'attr') ?>"><?= esc(lang('Playback.player.party.copy')) ?></button>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-party-leave><?= esc(lang('Playback.player.party.leave')) ?></button>
                </span>
            </div>
            <p class="small text-body-secondary mb-0 mt-1"><?= esc(lang('Playback.player.party.help')) ?></p>
        <?php endif ?>
        <p class="small mb-0 mt-1" role="status" data-party-note hidden></p>
    </div>
    <?php endif ?>

    <details class="mt-3">
        <summary><?= $t('about') ?></summary>
        <p class="mb-1" data-mode></p>
        <ul class="small text-body-secondary mb-0" data-reasons></ul>
    </details>
</div>
<?= $this->endSection() ?>
