<?php
/**
 * One button that changes what the profile keeps of a title. Variables: $titleId,
 * $action ("watched", "favorite" or "watchlist"), $value ("1" to set, "0" to
 * clear), $label, $symbol, $pressed (bool for a toggle, null otherwise), $hint
 * (the full name for screen readers, or null) and $from (My List tab, or null).
 */
?>
<form method="post" action="/titles/<?= $titleId ?>/<?= esc($action, 'attr') ?>" class="d-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="value" value="<?= esc($value, 'attr') ?>">
    <?php if ($from !== null): ?>
        <input type="hidden" name="from" value="<?= esc($from, 'attr') ?>">
    <?php endif ?>
    <button type="submit" class="btn btn-quiet<?= $pressed === true ? ' active' : '' ?>"
        <?php if ($pressed !== null): ?>aria-pressed="<?= $pressed ? 'true' : 'false' ?>"<?php endif ?>
        <?php if ($hint !== null): ?>aria-label="<?= esc($hint, 'attr') ?>"<?php endif ?>><?= icon($symbol) ?><?= esc($label) ?></button>
</form>
