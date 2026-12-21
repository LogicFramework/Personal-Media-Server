<?php
/** Poster card of a collection. Variables: $card (CollectionCard). */

use Modules\Activity\Services\Rules\WatchState;

$meta = lang('Browse.collection.parts', [$card->parts]);

if ($card->state === WatchState::Partial) {
    $meta .= ' · ' . lang('Browse.collection.left', [$card->remaining()]);
}
?>
<div>
    <a class="pms-card" href="<?= esc($card->url) ?>">
        <span class="pms-art pms-art-<?= art_tone($card->name) ?>">
            <?php if ($card->poster !== null): ?>
                <img src="<?= esc($card->poster, 'attr') ?>" alt="" loading="lazy" decoding="async">
            <?php else: ?>
                <?= icon('collection') ?>
            <?php endif ?>
            <?php if ($card->state === WatchState::Watched): ?>
                <span class="pms-badge"><?= icon('check') ?><span class="visually-hidden"><?= esc(lang('Browse.watched')) ?></span></span>
            <?php elseif ($card->state === WatchState::Partial): ?>
                <span class="pms-badge"><span aria-hidden="true"><?= $card->remaining() ?></span><span class="visually-hidden"><?= esc(lang('Browse.collection.left', [$card->remaining()])) ?></span></span>
            <?php endif ?>
        </span>
        <span class="pms-card-title" dir="auto"><?= esc($card->name) ?></span>
        <span class="pms-card-meta"><?= esc($meta) ?></span>
    </a>
</div>
