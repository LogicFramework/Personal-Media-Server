<?php
/**
 * Like and dislike, two toggles: pressing the one that is on clears it. Variables: $action
 * (the address the forms post to) and $mark (TitleMark or null).
 */
use Modules\Activity\Services\TitleMark;

?>
<div class="pms-taste d-flex gap-2" role="group" aria-label="<?= esc(lang('Browse.taste.label'), 'attr') ?>">
    <?php foreach ([TitleMark::Like, TitleMark::Dislike] as $choice): ?>
        <?php $on = $mark === $choice ?>
        <form method="post" action="<?= esc($action) ?>" class="d-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="value" value="<?= $on ? 'none' : $choice->value ?>">
            <button type="submit" class="btn btn-quiet<?= $on ? ' active' : '' ?>" aria-pressed="<?= $on ? 'true' : 'false' ?>"
                    title="<?= esc(lang('Browse.taste.' . $choice->value . 'Hint'), 'attr') ?>"><?= icon($choice === TitleMark::Like ? 'thumb-up' : 'thumb-down') ?><span><?= esc(lang('Browse.taste.' . $choice->value)) ?></span></button>
        </form>
    <?php endforeach ?>
</div>
