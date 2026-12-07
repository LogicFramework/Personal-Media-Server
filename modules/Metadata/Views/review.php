<?php /** Titles waiting for a decision. Variables: $items, $count, $page, $pages. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3"><?= esc(lang('Catalog.correction.review')) ?></h1>
<?= view('Modules\Catalog\Views\admin\tabs', ['current' => 'titles'], ['saveData' => false]) ?>
<section class="pms-panel">
    <h2 class="h5"><?= esc(lang('Metadata.web.waiting', [$count])) ?></h2>
    <?php if ($items === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Catalog.correction.none')) ?></p>
    <?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($items as $item): ?>
            <li class="list-group-item bg-transparent px-0">
                <a class="d-block text-break" dir="auto" href="/admin/titles/<?= $item->title->id ?>/match"><?= esc($item->title->name) ?><?= $item->title->year === null ? '' : ' (' . $item->title->year . ')' ?></a>
                <span class="small text-body-secondary"><?= esc(lang('Metadata.reasons.' . ($item->reason ?? 'none'))) ?></span>
            </li>
        <?php endforeach ?>
    </ul>
    <?php if ($pages > 1): ?>
        <nav class="d-flex align-items-center justify-content-between gap-3 mt-3" aria-label="<?= esc(lang('Catalog.pages'), 'attr') ?>">
            <?php if ($page > 1): ?>
                <a class="btn btn-quiet" rel="prev" href="/admin/review?page=<?= $page - 1 ?>"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Catalog.previous')) ?></a>
            <?php else: ?>
                <span></span>
            <?php endif ?>
            <span class="small text-body-secondary"><?= esc(lang('Catalog.pageOf', [$page, $pages])) ?></span>
            <?php if ($page < $pages): ?>
                <a class="btn btn-quiet" rel="next" href="/admin/review?page=<?= $page + 1 ?>"><?= esc(lang('Catalog.next')) ?><span class="pms-flip d-inline-flex"><?= icon('chevron') ?></span></a>
            <?php else: ?>
                <span></span>
            <?php endif ?>
        </nav>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
