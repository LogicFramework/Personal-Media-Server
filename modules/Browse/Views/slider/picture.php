<?php
/**
 * The picture of a slide, whole: the backdrop, else the cover, else a flat tile.
 *
 * Every layer has the size of the picture itself (the largest box of its shape that fits), so a
 * frame or a glow follows the picture and not the room around it.
 *
 * Variables: $picture (address or null), $poster (the picture is a cover), $tone, $first,
 * $glow and $frame (extra layers some designs draw behind the picture).
 */
$lazy = $first ? ' fetchpriority="high"' : ' loading="lazy"';
?>
<span class="pms-hs-pic<?= $poster ? ' pms-hs-pic-poster' : '' ?>" aria-hidden="true">
    <?php if ($picture === null): ?>
        <span class="pms-hs-blank pms-art-<?= $tone ?>"></span>
    <?php else: ?>
        <?php if ($glow ?? false): ?>
            <img class="pms-hs-glow" src="<?= esc($picture, 'attr') ?>" alt="" loading="lazy" decoding="async">
        <?php endif ?>
        <?php if ($frame ?? false): ?>
            <span class="pms-hs-frame"></span>
        <?php endif ?>
        <img class="pms-hs-img" src="<?= esc($picture, 'attr') ?>" alt=""<?= $lazy ?> decoding="async">
    <?php endif ?>
</span>
