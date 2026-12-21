<?php
/**
 * One title of the slider on Home (the owner's choice of six designs, 2026-12-21): the picture
 * is the ground of the slide, whole and as large as the slide can hold, at the far end; it fades
 * into the slide towards the start and along the bottom, and the text stands at the bottom of
 * the start, partly on the picture. On a phone and a tablet the text stands under it.
 *
 * Variables: $slide (HomeContent::slides()), $index, $count.
 */
$card    = $slide['card'];
$first   = $index === 0;
$tag     = $first ? 'h1' : 'h2';
$picture = $slide['backdrop'] ?? $card->poster;
$poster  = $slide['backdrop'] === null && $card->poster !== null;
$facts   = array_filter([
    (string) $card->episode,
    (string) $card->year,
    $card->minutesLeft === null ? '' : lang('Browse.minutesLeft', [$card->minutesLeft]),
], static fn (string $fact): bool => $fact !== '');
$overview = (string) ($slide['overview'] ?? '');
?>
<div class="pms-hs-slide<?= $first ? ' is-active' : '' ?>" data-slide role="group" aria-roledescription="slide"
     aria-label="<?= esc(lang('Browse.slider.of', [$index + 1, $count]), 'attr') ?>"<?= $first ? '' : ' inert' ?>>
    <div class="pms-hs-ground">
        <?php /* The picture and its fade have the size of the picture itself: the largest box of its shape that fits. */ ?>
        <span class="pms-hs-pic<?= $poster ? ' pms-hs-pic-poster' : '' ?>" aria-hidden="true">
            <?php if ($picture === null): ?>
                <span class="pms-hs-blank pms-art-<?= art_tone($card->name) ?>"></span>
            <?php else: ?>
                <img class="pms-hs-img" src="<?= esc($picture, 'attr') ?>" alt=""<?= $first ? ' fetchpriority="high"' : ' loading="lazy"' ?> decoding="async">
                <span class="pms-hs-fade"></span>
            <?php endif ?>
        </span>
    </div>
    <div class="pms-hs-text">
        <<?= $tag ?><?= $first ? ' id="featured"' : '' ?> class="pms-hs-title" dir="auto"><?= esc($card->name) ?></<?= $tag ?>>
        <?php if ($facts !== []): ?>
            <p class="pms-hs-facts"><?= esc(implode(' · ', $facts)) ?></p>
        <?php endif ?>
        <?php if ($overview !== ''): ?>
            <p class="pms-hs-overview" dir="auto"><?= esc($overview) ?></p>
        <?php endif ?>
        <div class="pms-hs-actions">
            <?php if ($slide['playFileId'] !== null): ?>
                <a class="btn btn-primary" href="/play/<?= $slide['playFileId'] ?>">
                    <?= icon('play') ?><?= esc(lang($card->percent === null ? 'Browse.play' : 'Browse.resume')) ?>
                </a>
            <?php endif ?>
            <a class="btn btn-quiet" href="<?= esc($card->url) ?>"><?= esc(lang('Browse.details')) ?></a>
        </div>
    </div>
</div>
