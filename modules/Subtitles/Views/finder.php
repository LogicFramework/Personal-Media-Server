<?php
/**
 * "Find subtitles" for one file; the script is public/assets/js/subtitle-finder.js.
 * Variables: $fileId, $auto (bool: search by itself when the profile has a language and the file has no subtitle in it).
 * Shown by the player and by the movie and episode pages.
 */
$strings = json_encode(lang('Subtitles.finder'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$id      = 'finder-' . $fileId;
?>
<div class="pms-finder" data-finder data-file="<?= (int) $fileId ?>" data-auto="<?= ($auto ?? false) ? '1' : '0' ?>"
     data-strings="<?= esc($strings, 'attr') ?>">
    <button type="button" class="btn btn-quiet" data-finder-open aria-expanded="false" aria-controls="<?= $id ?>">
        <?= esc(lang('Subtitles.finder.find')) ?>
    </button>
    <div class="pms-finder-panel" id="<?= $id ?>" data-finder-panel hidden>
        <p class="small mb-2" role="status" data-finder-status></p>
        <ul class="list-unstyled mb-2" data-finder-results></ul>
        <button type="button" class="btn btn-quiet btn-sm" data-finder-retry hidden><?= esc(lang('Subtitles.finder.retry')) ?></button>
        <a class="btn btn-link btn-sm" href="/profiles" data-finder-profile hidden><?= esc(lang('Subtitles.finder.profile')) ?></a>
        <p class="small text-body-secondary mb-0"><?= esc(lang('Subtitles.finder.credit')) ?></p>
    </div>
</div>
