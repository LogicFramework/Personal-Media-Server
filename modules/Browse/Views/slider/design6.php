<?php
/**
 * Design 6, Full-Height Backdrop: the picture is the ground of the slide, as tall as the slide
 * allows and at its far end; it fades into the slide towards the start, and the text stands at
 * the bottom of the start, partly on the picture.
 * Variables: $slide, $card, $facts, $tag, $first, and those of the picture.
 */
?>
<div class="pms-hd6-ground">
    <?= view('Modules\Browse\Views\slider\picture', $picture + ['frame' => true], ['saveData' => false]) ?>
</div>
<div class="pms-hd6-text">
    <?= view('Modules\Browse\Views\slider\title', ['card' => $card, 'tag' => $tag, 'first' => $first], ['saveData' => false]) ?>
    <?php if ($facts !== []): ?>
        <p class="pms-hs-facts"><?= esc(implode(' · ', $facts)) ?></p>
    <?php endif ?>
    <?php if ($overview !== ''): ?>
        <p class="pms-hs-overview" dir="auto"><?= esc($overview) ?></p>
    <?php endif ?>
    <?= view('Modules\Browse\Views\slider\actions', ['slide' => $slide, 'card' => $card], ['saveData' => false]) ?>
</div>
