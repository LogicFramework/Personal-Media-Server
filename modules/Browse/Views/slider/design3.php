<?php
/**
 * Design 3, Immersive Hero: the picture lights the room. A blurred copy of it glows behind it and
 * the text stands centred under it.
 * Variables: $slide, $card, $facts, $tag, $first, and those of the picture.
 */
?>
<?= view('Modules\Browse\Views\slider\picture', $picture + ['glow' => true], ['saveData' => false]) ?>
<div class="pms-hd3-text">
    <?= view('Modules\Browse\Views\slider\title', ['card' => $card, 'tag' => $tag, 'first' => $first], ['saveData' => false]) ?>
    <?php if ($facts !== []): ?>
        <p class="pms-hs-facts"><?= esc(implode(' · ', $facts)) ?></p>
    <?php endif ?>
    <?php if ($overview !== ''): ?>
        <p class="pms-hs-overview" dir="auto"><?= esc($overview) ?></p>
    <?php endif ?>
    <?= view('Modules\Browse\Views\slider\actions', ['slide' => $slide, 'card' => $card], ['saveData' => false]) ?>
</div>
