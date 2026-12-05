<?php use App\Support\Preview\SampleCatalog; ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/row', ['id' => 'row-recent', 'heading' => lang('Preview.recent'), 'items' => $recent], ['saveData' => false]) ?>

<h1 class="pms-section-title"><?= esc(lang('Preview.allMovies')) ?></h1>
<form method="get" action="/preview/movies" data-live-search>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <label class="visually-hidden" for="q"><?= esc(lang('App.nav.search')) ?></label>
        <input class="form-control pms-search" type="search" id="q" name="q" maxlength="100" autocomplete="off"
               placeholder="<?= esc(lang('Preview.searchHint'), 'attr') ?>" value="<?= esc($filters['q'], 'attr') ?>">
        <input class="btn-check" type="checkbox" id="unwatched" name="unwatched" value="1" <?= $filters['unwatched'] ? 'checked' : '' ?>>
        <label class="btn btn-quiet" for="unwatched"><?= esc(lang('Preview.unwatched')) ?></label>
        <button class="btn btn-quiet" type="button" data-bs-toggle="collapse" data-bs-target="#filters"
                aria-expanded="false" aria-controls="filters"><?= icon('filter') ?><?= esc(lang('Preview.filters')) ?></button>
        <button class="btn btn-primary" type="submit" name="surprise" value="1"><?= icon('shuffle') ?><?= esc(lang('Preview.surprise')) ?></button>
    </div>
    <div class="collapse" id="filters">
        <div class="pms-panel row g-3 mx-0 mb-3">
            <div class="col-sm-6">
                <label class="form-label" for="genre"><?= esc(lang('Preview.genre')) ?></label>
                <select class="form-select" id="genre" name="genre">
                    <option value=""><?= esc(lang('Preview.anyGenre')) ?></option>
                    <?php foreach (SampleCatalog::GENRES as $genre): ?>
                        <option value="<?= $genre ?>" <?= $filters['genre'] === $genre ? 'selected' : '' ?>><?= esc(lang('Preview.genres.' . $genre)) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="col-sm-6">
                <label class="form-label" for="sort"><?= esc(lang('Preview.sort')) ?></label>
                <select class="form-select" id="sort" name="sort">
                    <?php foreach (SampleCatalog::SORTS as $sort): ?>
                        <option value="<?= $sort ?>" <?= $filters['sort'] === $sort ? 'selected' : '' ?>><?= esc(lang('Preview.sorts.' . $sort)) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="col-12"><button class="btn btn-outline-primary" type="submit"><?= esc(lang('Preview.apply')) ?></button></div>
        </div>
    </div>
</form>
<div id="results" aria-live="polite">
    <p class="small text-body-secondary"><?= esc(lang('Preview.count', [count($found)])) ?></p>
    <?php if ($found === []): ?>
        <p class="pms-panel text-center"><?= esc(lang('Preview.noResults')) ?></p>
    <?php else: ?>
        <div class="pms-grid">
            <?php foreach ($found as $item): ?>
                <?= view('components/card', ['item' => $item], ['saveData' => false]) ?>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('dock') ?>
<?= view('components/remote', [], ['saveData' => false]) ?>
<?= $this->endSection() ?>
