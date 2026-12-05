<?php
/**
 * Folder picker. Variables: $address, $starts (list of root and path), $folder
 * (the folder being looked at, or null).
 */
$link = static fn (string $root, string $path): string => $address . '?' . http_build_query(['root' => $root, 'path' => $path]);
?>
<h2 class="h6"><?= esc(lang('Library.web.startingPoints')) ?></h2>
<div class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach ($starts as $start): ?>
        <a class="btn btn-sm btn-outline-primary text-break" dir="ltr" href="<?= esc($link($start['root'], $start['path']), 'attr') ?>"><?= esc($start['root'] . ':' . $start['path']) ?></a>
    <?php endforeach ?>
</div>
<?php if ($folder !== null): ?>
    <p class="mb-2"><?= esc(lang('Library.web.selected')) ?> <strong class="text-break" dir="ltr"><?= esc($folder['root'] . ':' . $folder['path']) ?></strong></p>
    <div class="list-group mb-3">
        <?php if ($folder['parent'] !== null): ?>
            <a class="list-group-item list-group-item-action" href="<?= esc($link($folder['root'], $folder['parent']), 'attr') ?>"><?= icon('back') ?> <?= esc(lang('Library.web.up')) ?></a>
        <?php endif ?>
        <?php foreach ($folder['children'] as $child): ?>
            <a class="list-group-item list-group-item-action text-break" dir="auto" href="<?= esc($link($folder['root'], $child), 'attr') ?>"><?= esc(basename('/' . $child)) ?></a>
        <?php endforeach ?>
        <?php if ($folder['children'] === []): ?>
            <span class="list-group-item text-body-secondary"><?= esc(lang('Library.web.noSubfolders')) ?></span>
        <?php endif ?>
    </div>
<?php endif ?>
