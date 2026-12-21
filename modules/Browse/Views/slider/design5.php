<?php
/**
 * Design 5, Creative: a strip of film runs across the slide and the picture is the frame in the
 * gate. The name stands over the strip like a title card, the rest under it.
 * Variables: $slide, $card, $facts, $tag, $first, and those of the picture.
 */
?>
<div class="pms-hd5-top">
    <?= view('Modules\Browse\Views\slider\title', ['card' => $card, 'tag' => $tag, 'first' => $first], ['saveData' => false]) ?>
    <?php if ($facts !== []): ?>
        <p class="pms-hs-facts"><?= esc(implode(' · ', $facts)) ?></p>
    <?php endif ?>
</div>
<div class="pms-hd5-film">
    <?= view('Modules\Browse\Views\slider\picture', $picture + ['frame' => true], ['saveData' => false]) ?>
</div>
<div class="pms-hd5-credits">
    <?php if ($overview !== ''): ?>
        <p class="pms-hs-overview" dir="auto"><?= esc($overview) ?></p>
    <?php endif ?>
    <?= view('Modules\Browse\Views\slider\actions', ['slide' => $slide, 'card' => $card], ['saveData' => false]) ?>
</div>
