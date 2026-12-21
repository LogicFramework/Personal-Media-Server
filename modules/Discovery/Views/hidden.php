<?php /** Variables: $items (SuggestionPages::hidden()). */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<link rel="stylesheet" href="<?= esc(asset('/assets/css/discover.css'), 'attr') ?>">
<h1 class="h3 mb-1"><?= esc(lang('Discovery.hidden.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Discovery.hidden.lede')) ?></p>
<p class="small"><a href="/suggestions"><?= esc(lang('Discovery.title')) ?></a></p>
<?php if ($items === []): ?>
    <p class="pms-panel"><?= esc(lang('Discovery.hidden.empty')) ?></p>
<?php else: ?>
    <ul class="list-group">
        <?php foreach ($items as $item): ?>
            <?= view('Modules\Discovery\Views\listed', ['item' => $item, 'actions' => ['restore'], 'from' => '/suggestions/hidden', 'note' => lang('Discovery.hidden.mark.' . $item['mark'])], ['saveData' => false]) ?>
        <?php endforeach ?>
    </ul>
<?php endif ?>
<?= $this->endSection() ?>
