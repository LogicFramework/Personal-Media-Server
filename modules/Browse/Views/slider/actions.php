<?php /** Play and details. Variables: $slide, $card. */ ?>
<div class="pms-hs-actions">
    <?php if ($slide['playFileId'] !== null): ?>
        <a class="btn btn-primary" href="/play/<?= $slide['playFileId'] ?>">
            <?= icon('play') ?><?= esc(lang($card->percent === null ? 'Browse.play' : 'Browse.resume')) ?>
        </a>
    <?php endif ?>
    <a class="btn btn-quiet" href="<?= esc($card->url) ?>"><?= esc(lang('Browse.details')) ?></a>
</div>
