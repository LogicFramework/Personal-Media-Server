<?php
/**
 * Design 4, Floating Composition: the picture floats high at the start, the text stands low at the
 * end, and a few plain shapes lie in layers behind them.
 * Variables: $slide, $card, $facts, $tag, $first, and those of the picture.
 */
?>
<span class="pms-hd4-ring" aria-hidden="true"></span>
<span class="pms-hd4-dots" aria-hidden="true"></span>
<span class="pms-hd4-disc" aria-hidden="true"></span>
<div class="pms-hd4-float">
    <?= view('Modules\Browse\Views\slider\picture', $picture + ['frame' => true], ['saveData' => false]) ?>
</div>
<div class="pms-hd4-text">
    <?php if ($facts !== []): ?>
        <p class="pms-hd4-chips">
            <?php foreach ($facts as $fact): ?>
                <span><?= esc($fact) ?></span>
            <?php endforeach ?>
        </p>
    <?php endif ?>
    <?= view('Modules\Browse\Views\slider\title', ['card' => $card, 'tag' => $tag, 'first' => $first], ['saveData' => false]) ?>
    <?php if ($overview !== ''): ?>
        <p class="pms-hs-overview" dir="auto"><?= esc($overview) ?></p>
    <?php endif ?>
    <?= view('Modules\Browse\Views\slider\actions', ['slide' => $slide, 'card' => $card], ['saveData' => false]) ?>
</div>
