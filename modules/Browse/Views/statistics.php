<?php /** /statistics. Variables: $stats (ViewingStatistics::of()). */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3"><?= esc(lang('Browse.stats.title')) ?></h1>
<?= view('Modules\Browse\Views\stats-body', ['stats' => $stats, 'base' => '/statistics', 'people' => false], ['saveData' => false]) ?>
<?= $this->endSection() ?>
