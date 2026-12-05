<?php
/** Records to choose from. Variables: $records (tmdb_id, name, original_name, year, overview), $action. */
?>
<ul class="list-group list-group-flush">
    <?php foreach ($records as $record): ?>
        <li class="list-group-item bg-transparent px-0">
            <strong class="d-block text-break" dir="auto"><?= esc((string) $record['name']) ?><?= $record['year'] === null ? '' : ' (' . (int) $record['year'] . ')' ?></strong>
            <?php if ($record['original_name'] !== null && $record['original_name'] !== $record['name']): ?>
                <span class="d-block small text-break" dir="auto"><?= esc($record['original_name']) ?></span>
            <?php endif ?>
            <?php if ($record['overview'] !== null): ?>
                <span class="d-block small text-body-secondary text-break" dir="auto"><?= esc(mb_strimwidth($record['overview'], 0, 300, '…')) ?></span>
            <?php endif ?>
            <form method="post" action="<?= esc($action, 'attr') ?>" class="d-flex flex-wrap align-items-center gap-2 mt-1">
                <?= csrf_field() ?>
                <input type="hidden" name="tmdb_id" value="<?= (int) $record['tmdb_id'] ?>">
                <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Metadata.web.use')) ?></button>
                <span class="small text-body-secondary"><?= esc(lang('Metadata.web.number', [(string) (int) $record['tmdb_id']])) ?></span>
            </form>
        </li>
    <?php endforeach ?>
</ul>
