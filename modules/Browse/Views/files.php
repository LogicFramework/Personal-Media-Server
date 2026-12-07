<?php
/**
 * The files that play a title. Variables: $files, $correct, $playable (bool, offer to play each present file),
 * $autoSubtitles (bool, optional: look for subtitles in the profile's language when the page opens).
 */
$parts = count(array_unique(array_column($files, 'part'))) > 1;
?>
<ul class="list-unstyled mb-0">
    <?php foreach ($files as $entry): ?>
        <li class="d-flex flex-wrap align-items-center gap-2 py-1">
            <span class="pms-title-text">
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
            </span>
            <?php if ($playable && $entry->file->status === 'present'): ?>
                <a class="btn btn-quiet pms-quick" href="/play/<?= $entry->file->id ?>"
                   aria-label="<?= esc(lang('Browse.title.playFile') . ': ' . $entry->file->name, 'attr') ?>"><?= icon('play') ?></a>
                <div class="w-100">
                    <?= view('Modules\Subtitles\Views\finder', ['fileId' => $entry->file->id, 'auto' => ($autoSubtitles ?? false) && count($files) === 1], ['saveData' => false]) ?>
                </div>
            <?php endif ?>
        </li>
    <?php endforeach ?>
</ul>
