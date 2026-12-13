<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-page-head">
    <div><h1 class="h3 mb-0"><?= esc(lang('Library.web.title')) ?></h1></div>
    <?php if ($canManageAny): ?>
        <form method="post" action="/libraries/scan-all" class="d-inline">
            <?= csrf_field() ?>
            <button class="btn btn-quiet" type="submit"><?= esc(lang('Library.web.scanAll')) ?></button>
        </form>
    <?php endif ?>
    <?php if ($isAdmin): ?>
        <a class="btn btn-quiet" href="/admin/folders"><?= icon('users') ?><?= esc(lang('Library.web.access')) ?></a>
    <?php endif ?>
    <?php if ($canCreate): ?>
        <a class="btn btn-primary" href="/libraries/new"><?= icon('plus') ?><?= esc(lang('Library.web.create')) ?></a>
    <?php endif ?>
</div>

<?php if (! $canCreate): ?>
    <p class="alert alert-secondary"><?= esc(lang('Library.web.noFolders')) ?></p>
<?php endif ?>

<?php if (array_filter($groups) === []): ?>
    <?= view('components/empty', ['symbol' => 'folder', 'heading' => lang('Library.web.empty'), 'text' => lang('Library.web.emptyText'), 'level' => 'h2'], ['saveData' => false]) ?>
<?php endif ?>

<?php foreach (array_filter($groups) as $group => $libraries): ?>
    <h2 class="pms-section-title"><?= esc(lang('Library.web.groups.' . $group)) ?></h2>
    <ul class="pms-tiles list-unstyled">
        <?php foreach ($libraries as $library): ?>
            <li>
                <a class="pms-tile h-100" href="/libraries/<?= $library->id ?>">
                    <span class="pms-symbol"><?= icon($library->kind->value === 'shows' ? 'tv' : 'movie') ?></span>
                    <span class="pms-tile-text">
                        <span class="d-block fw-semibold text-break" dir="auto"><?= esc($library->name) ?></span>
                        <span class="d-block small text-body-secondary">
                            <?= esc(lang('Library.web.kinds.' . $library->kind->value)) ?>
                            <?php if ($group === 'shared' && isset($owners[$library->ownerUserId])): ?>
                                · <?= esc(lang('Library.web.ownedBy', [$owners[$library->ownerUserId]])) ?>
                            <?php endif ?>
                        </span>
                        <?php if (! $library->enabled): ?>
                            <span class="pms-tag pms-tag-warning mt-1"><?= esc(lang('Library.web.disabled')) ?></span>
                        <?php endif ?>
                    </span>
                    <span class="pms-flip d-inline-flex text-body-secondary"><?= icon('chevron') ?></span>
                </a>
            </li>
        <?php endforeach ?>
    </ul>
<?php endforeach ?>
<?= $this->endSection() ?>
