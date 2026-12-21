<?php
/**
 * Design 2, Modern Split Screen: a text panel with a slanted edge beside a zone of its own for the
 * picture, which stands on a thin offset frame.
 * Variables: $slide, $card, $facts, $tag, $first, and those of the picture.
 */
?>
<div class="pms-hd2-zone">
    <?= view('Modules\Browse\Views\slider\picture', $picture + ['frame' => true], ['saveData' => false]) ?>
</div>
<div class="pms-hd2-panel">
    <?php if ($facts !== []): ?>
        <p class="pms-hs-facts"><?= esc(implode(' · ', $facts)) ?></p>
    <?php endif ?>
    <?= view('Modules\Browse\Views\slider\title', ['card' => $card, 'tag' => $tag, 'first' => $first], ['saveData' => false]) ?>
    <?php if ($overview !== ''): ?>
        <p class="pms-hs-overview" dir="auto"><?= esc($overview) ?></p>
    <?php endif ?>
    <?= view('Modules\Browse\Views\slider\actions', ['slide' => $slide, 'card' => $card], ['saveData' => false]) ?>
</div>
