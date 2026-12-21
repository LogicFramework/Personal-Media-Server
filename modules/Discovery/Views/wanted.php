<?php /** Variables: $items (SuggestionPages::wanted()). */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<link rel="stylesheet" href="<?= esc(asset('/assets/css/discover.css'), 'attr') ?>">
<h1 class="h3 mb-1"><?= esc(lang('Discovery.wanted.title')) ?></h1>
<p class="text-body-secondary mb-1"><?= esc(lang('Discovery.wanted.lede')) ?></p>
<p class="small text-body-secondary"><?= esc(lang('Discovery.wanted.adminSees')) ?></p>
<p class="small"><a href="/suggestions"><?= esc(lang('Discovery.title')) ?></a></p>
<?php if ($items === []): ?>
    <p class="pms-panel"><?= esc(lang('Discovery.wanted.empty')) ?></p>
<?php else: ?>
    <ul class="list-group">
        <?php foreach ($items as $item): ?>
            <?= view('Modules\Discovery\Views\listed', ['item' => $item, 'actions' => ['unwant'], 'from' => '/suggestions/wanted', 'note' => null], ['saveData' => false]) ?>
        <?php endforeach ?>
    </ul>
<?php endif ?>
<?= $this->endSection() ?>
