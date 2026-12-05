<?php /** A section whose content is not built yet. Variables: $symbol, $heading. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/empty', ['symbol' => $symbol, 'heading' => $heading, 'text' => lang('App.home.empty')], ['saveData' => false]) ?>
<?= $this->endSection() ?>
