<?php /** Files waiting for a person, and ignored ones. Variables: $lists. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => 'review'], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Catalog.correction.review')) ?></h1>
<?= view('Modules\Catalog\Views\admin\tabs', ['current' => 'files'], ['saveData' => false]) ?>
<?php foreach ($lists as $state => ['count' => $count, 'files' => $files]): ?>
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Catalog.correction.lists.' . $state, [$count])) ?></h2>
        <?php if ($files === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Catalog.correction.none')) ?></p>
        <?php endif ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($files as $file): ?>
                <li class="list-group-item bg-transparent px-0">
                    <a class="d-block text-break" dir="ltr" href="/admin/files/<?= $file->id ?>"><?= esc($file->relativePath) ?></a>
                    <span class="small text-body-secondary" dir="auto"><?= esc($file->libraryName) ?></span>
                </li>
            <?php endforeach ?>
        </ul>
        <?php if ($count > count($files)): ?>
            <p class="small text-body-secondary mb-0"><?= esc(lang('Catalog.correction.more', [count($files)])) ?></p>
        <?php endif ?>
    </section>
<?php endforeach ?>
<?= $this->endSection() ?>
