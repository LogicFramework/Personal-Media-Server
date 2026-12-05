<?php
/** The files that play a title. Variables: $files, $correct. */
$parts = count(array_unique(array_column($files, 'part'))) > 1;
?>
<ul class="list-unstyled mb-0">
    <?php foreach ($files as $entry): ?>
        <li class="py-1">
            <span class="d-block small text-break" dir="auto"><?= esc($entry->file->name) ?></span>
            <span class="d-flex flex-wrap align-items-center gap-2 small text-body-secondary">
                <?php if ($parts): ?>
                    <span class="badge text-bg-secondary"><?= esc(lang('Catalog.part', [$entry->part])) ?></span>
                <?php endif ?>
                <?php if ($entry->version !== null): ?>
                    <span class="badge text-bg-secondary" dir="auto"><?= esc($entry->version) ?></span>
                <?php endif ?>
                <?php if ($entry->file->durationMs !== null): ?>
                    <span><?= esc(lang('Catalog.minutes', [max(1, (int) round($entry->file->durationMs / 60000))])) ?></span>
                <?php endif ?>
                <?php if ($entry->file->status !== 'present'): ?>
                    <span class="badge text-bg-warning"><?= esc(lang('Catalog.statuses.' . $entry->file->status)) ?></span>
                <?php endif ?>
                <?php if ($correct): ?>
                    <a href="/admin/files/<?= $entry->file->id ?>"><?= esc(lang('Catalog.correction.openFile')) ?></a>
                <?php endif ?>
            </span>
        </li>
    <?php endforeach ?>
</ul>
