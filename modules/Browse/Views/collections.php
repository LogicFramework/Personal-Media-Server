<?php
/** The collections. Variables: $title, $nav, $filters, $listing, $cards. */

$path  = '/collections';
$query = $filters->query();
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="pms-section-title"><?= esc($title) ?></h1>
<form method="get" action="<?= $path ?>" data-live-search role="search" class="d-flex flex-wrap gap-2 mb-3">
    <label class="visually-hidden" for="q"><?= esc(lang('Browse.list.search')) ?></label>
    <input class="form-control pms-search" type="search" id="q" name="q" maxlength="100" autocomplete="off"
           placeholder="<?= esc(lang('Browse.list.search'), 'attr') ?>" value="<?= esc($filters->text, 'attr') ?>">
    <button class="btn btn-outline-primary" type="submit"><?= icon('filter') ?><?= esc(lang('Browse.list.apply')) ?></button>
</form>
<p class="visually-hidden" role="status" data-live-status></p>

<div id="results">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <span class="small text-body-secondary me-auto" data-live-count><?= esc(lang('Browse.collection.count', [$listing->total])) ?></span>
        <?php if (! $filters->isPlain()): ?>
            <a class="small" href="<?= $path ?>"><?= esc(lang('Browse.list.clear')) ?></a>
        <?php endif ?>
    </div>

    <?php if ($listing->total === 0): ?>
        <?php if ($filters->isPlain()): ?>
            <?= view('components/empty', ['symbol' => 'collection', 'heading' => $title, 'text' => lang('Browse.collection.empty'), 'level' => 'h2'], ['saveData' => false]) ?>
        <?php else: ?>
            <p class="pms-panel text-center"><?= esc(lang('Browse.list.noResults')) ?></p>
        <?php endif ?>
    <?php else: ?>
        <div class="pms-grid">
            <?php foreach ($cards as $card): ?>
                <?= view('Modules\Browse\Views\collection-card', ['card' => $card], ['saveData' => false]) ?>
            <?php endforeach ?>
        </div>
    <?php endif ?>

    <?= view('Modules\Browse\Views\pager', ['page' => $listing->page, 'pages' => $listing->pages, 'path' => $path, 'query' => $query], ['saveData' => false]) ?>
</div>
<?= $this->endSection() ?>
