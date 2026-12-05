<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <h1 class="h3 mb-0 me-auto"><?= esc(lang('Library.web.title')) ?></h1>
    <?php if ($isAdmin): ?>
        <a class="btn btn-quiet" href="/admin/folders"><?= esc(lang('Library.web.access')) ?></a>
    <?php endif ?>
    <?php if ($canCreate): ?>
        <a class="btn btn-primary" href="/libraries/new"><?= icon('plus') ?> <?= esc(lang('Library.web.create')) ?></a>
    <?php endif ?>
</div>

<?php if (! $canCreate): ?>
    <p class="alert alert-secondary"><?= esc(lang('Library.web.noFolders')) ?></p>
<?php endif ?>

<?php if (array_filter($groups) === []): ?>
    <?= view('components/empty', ['symbol' => 'movie', 'heading' => lang('Library.web.empty'), 'text' => lang('Library.web.emptyText')], ['saveData' => false]) ?>
<?php endif ?>

<?php foreach (array_filter($groups) as $group => $libraries): ?>
    <h2 class="h5 mt-4"><?= esc(lang('Library.web.groups.' . $group)) ?></h2>
    <div class="list-group">
        <?php foreach ($libraries as $library): ?>
            <a class="list-group-item list-group-item-action d-flex flex-wrap align-items-center gap-2" href="/libraries/<?= $library->id ?>">
                <span class="me-auto text-break" dir="auto"><?= esc($library->name) ?></span>
                <?php if ($group === 'shared' && isset($owners[$library->ownerUserId])): ?>
                    <span class="small text-body-secondary"><?= esc(lang('Library.web.ownedBy', [$owners[$library->ownerUserId]])) ?></span>
                <?php endif ?>
                <?php if (! $library->enabled): ?>
                    <span class="badge text-bg-warning"><?= esc(lang('Library.web.disabled')) ?></span>
                <?php endif ?>
                <span class="badge text-bg-secondary"><?= esc(lang('Library.web.kinds.' . $library->kind->value)) ?></span>
            </a>
        <?php endforeach ?>
    </div>
<?php endforeach ?>
<?= $this->endSection() ?>
