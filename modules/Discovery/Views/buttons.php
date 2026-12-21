<?php
/**
 * The buttons of one title. Variables: $kind, $tmdbId, $name, $actions (list of action names),
 * $from (the page to come back to) and, optionally, $label (the text of a single button).
 */
$label ??= null;
?>
<div class="pms-discover-actions d-flex flex-wrap gap-2" role="group" aria-label="<?= esc(lang('Discovery.actions.label', [$name]), 'attr') ?>">
    <?php foreach ($actions as $action): ?>
        <form method="post" action="/suggestions/mark" data-discover-mark>
            <?= csrf_field() ?>
            <input type="hidden" name="kind" value="<?= esc($kind, 'attr') ?>">
            <input type="hidden" name="tmdb_id" value="<?= (int) $tmdbId ?>">
            <input type="hidden" name="action" value="<?= esc($action, 'attr') ?>">
            <input type="hidden" name="from" value="<?= esc($from, 'attr') ?>">
            <button type="submit" class="btn btn-sm <?= $action === 'want' ? 'btn-primary' : 'btn-quiet' ?>"><?= esc($label ?? lang('Discovery.actions.' . $action)) ?></button>
        </form>
    <?php endforeach ?>
</div>
