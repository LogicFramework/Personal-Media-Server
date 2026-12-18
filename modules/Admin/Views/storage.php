<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
// Binary units, as the server page shows free space.
$size = static function (int $bytes): string {
    foreach (['TiB' => 40, 'GiB' => 30, 'MiB' => 20] as $unit => $power) {
        if ($bytes >= 2 ** $power) {
            return number_format($bytes / 2 ** $power, 1) . ' ' . $unit;
        }
    }

    return number_format($bytes / 1024, 0) . ' KiB';
};
?>
<h1 class="h3"><?= esc(lang('Admin.storage.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.storage.help', [$size($bytes)])) ?></p>
<nav class="d-flex flex-wrap gap-2 mb-3" aria-label="<?= esc(lang('Admin.storage.filter'), 'attr') ?>">
    <a class="btn btn-sm <?= $watched ? 'btn-quiet' : 'btn-primary' ?>" href="/admin/storage" <?= $watched ? '' : 'aria-current="page"' ?>><?= esc(lang('Admin.storage.largest')) ?></a>
    <a class="btn btn-sm <?= $watched ? 'btn-primary' : 'btn-quiet' ?>" href="/admin/storage?watched=1" <?= $watched ? 'aria-current="page"' : '' ?>><?= esc(lang('Admin.storage.watchedByAll')) ?></a>
</nav>
<section class="pms-panel">
    <?php if ($titles === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang($watched ? 'Admin.storage.noneWatched' : 'Admin.storage.none')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= esc(lang('Admin.storage.titleColumn')) ?></th>
                        <th scope="col" class="text-end"><?= esc(lang('Admin.storage.size')) ?></th>
                        <th scope="col" class="text-end"><?= esc(lang('Admin.storage.files')) ?></th>
                        <th scope="col"><?= esc(lang('Admin.storage.watchedBy')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($titles as $title): ?>
                        <tr>
                            <td>
                                <a class="fw-semibold text-break" href="/titles/<?= $title['id'] ?>" dir="auto"><?= esc($title['name'] . ($title['year'] !== null ? ' (' . $title['year'] . ')' : '')) ?></a>
                                <div class="small text-body-secondary"><span dir="auto"><?= esc($title['library']) ?></span> · <?= esc(lang('Admin.storage.kinds.' . $title['kind'])) ?></div>
                            </td>
                            <td class="text-end text-nowrap" dir="ltr"><?= esc($size($title['bytes'])) ?></td>
                            <td class="text-end"><?= $title['files'] ?></td>
                            <td>
                                <span class="pms-tag <?= $profiles > 0 && $title['watchedBy'] >= $profiles ? 'pms-tag-ok' : '' ?>">
                                    <?= esc(lang('Admin.storage.watchedOf', [$title['watchedBy'], $profiles])) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
<p class="small text-body-secondary mt-2"><?= esc(lang('Admin.storage.note', [\Modules\Admin\Services\StorageReport::LIMIT])) ?></p>
<?= $this->endSection() ?>
