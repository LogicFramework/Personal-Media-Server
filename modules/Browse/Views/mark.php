<?php
/**
 * One button that changes what the profile keeps of a title. Variables: $titleId,
 * $action ("watched", "favorite" or "watchlist"), $value ("1" to set, "0" to
 * clear), $label, $symbol, $pressed (bool for a toggle, null otherwise), $hint
 * (the full name for screen readers, or null), $from (My List tab, or null) and
 * $compact (optional: a round button with the symbol only).
 */
$compact = $compact ?? false;
?>
<form method="post" action="/titles/<?= $titleId ?>/<?= esc($action, 'attr') ?>" class="d-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="value" value="<?= esc($value, 'attr') ?>">
    <?php if ($from !== null): ?>
        <input type="hidden" name="from" value="<?= esc($from, 'attr') ?>">
    <?php endif ?>
    <button type="submit" class="btn btn-quiet<?= $compact ? ' pms-round' : '' ?><?= $pressed === true ? ' active' : '' ?>"
        <?php if ($compact): ?>title="<?= esc($hint ?? $label, 'attr') ?>"<?php endif ?>
        <?php if ($pressed !== null): ?>aria-pressed="<?= $pressed ? 'true' : 'false' ?>"<?php endif ?>
        <?php if ($hint !== null): ?>aria-label="<?= esc($hint, 'attr') ?>"<?php endif ?>><?= icon($symbol) ?><span<?= $compact ? ' class="visually-hidden"' : '' ?>><?= esc($label) ?></span></button>
</form>
