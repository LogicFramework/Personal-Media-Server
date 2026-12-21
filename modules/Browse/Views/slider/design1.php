<?php
/**
 * Design 1, Premium Minimalist: the picture large on a flat ground, one quiet line of text under it.
 * Variables: $slide, $card, $facts, $tag, $first, and those of the picture.
 */
?>
<?= view('Modules\Browse\Views\slider\picture', $picture, ['saveData' => false]) ?>
<div class="pms-hd1-bar">
    <div class="pms-hd1-head">
        <?= view('Modules\Browse\Views\slider\title', ['card' => $card, 'tag' => $tag, 'first' => $first], ['saveData' => false]) ?>
        <?php if ($facts !== []): ?>
            <p class="pms-hs-facts"><?= esc(implode(' · ', $facts)) ?></p>
        <?php endif ?>
    </div>
    <?php if ($overview !== ''): ?>
        <p class="pms-hs-overview" dir="auto"><?= esc($overview) ?></p>
    <?php endif ?>
    <?= view('Modules\Browse\Views\slider\actions', ['slide' => $slide, 'card' => $card], ['saveData' => false]) ?>
</div>
