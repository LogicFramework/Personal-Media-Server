<?php /** Movies or shows. Variables: $heading, $nav, $symbol, $listing, $posters. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?php if ($listing->total === 0): ?>
    <?= view('components/empty', ['symbol' => $symbol, 'heading' => $heading, 'text' => lang('Catalog.empty')], ['saveData' => false]) ?>
<?php else: ?>
    <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
        <h1 class="h3 mb-0 me-auto"><?= esc($heading) ?></h1>
        <span class="text-body-secondary"><?= esc(lang('Catalog.count', [$listing->total])) ?></span>
    </div>
    <div class="pms-grid">
        <?php foreach ($listing->titles as $item): ?>
            <a class="pms-card" href="/titles/<?= $item->id ?>">
                <span class="pms-art pms-art-<?= $item->id % 8 + 1 ?>">
                    <?php if (isset($posters[$item->id])): ?>
                        <img src="<?= esc($posters[$item->id], 'attr') ?>" alt="" loading="lazy" decoding="async">
                    <?php else: ?>
                        <?= icon($symbol) ?>
                    <?php endif ?>
                </span>
                <span class="pms-card-title" dir="auto"><?= esc($item->name) ?></span>
                <span class="pms-card-meta"><?= esc((string) $item->year) ?></span>
            </a>
        <?php endforeach ?>
    </div>
    <?php if ($listing->pages > 1): ?>
        <nav class="d-flex flex-wrap align-items-center justify-content-center gap-3 mt-4" aria-label="<?= esc(lang('Catalog.pages'), 'attr') ?>">
            <?php if ($listing->page > 1): ?>
                <a class="btn btn-quiet" rel="prev" href="/<?= esc($nav, 'attr') ?>?page=<?= $listing->page - 1 ?>"><?= esc(lang('Catalog.previous')) ?></a>
            <?php endif ?>
            <span class="text-body-secondary"><?= esc(lang('Catalog.pageOf', [$listing->page, $listing->pages])) ?></span>
            <?php if ($listing->page < $listing->pages): ?>
                <a class="btn btn-quiet" rel="next" href="/<?= esc($nav, 'attr') ?>?page=<?= $listing->page + 1 ?>"><?= esc(lang('Catalog.next')) ?></a>
            <?php endif ?>
        </nav>
    <?php endif ?>
<?php endif ?>
<?= $this->endSection() ?>
