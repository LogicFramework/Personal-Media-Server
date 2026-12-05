<?php /** Variables: $symbol, $heading, $text, $level (optional, heading element). */ ?>
<?php $level = ($level ?? '') === 'h2' ? 'h2' : 'h1' ?>
<div class="pms-panel pms-empty">
    <?= icon($symbol) ?>
    <<?= $level ?> class="h4"><?= esc($heading) ?></<?= $level ?>>
    <p class="text-body-secondary mb-0"><?= esc($text) ?></p>
</div>
