<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/empty', ['symbol' => 'movie', 'heading' => lang('App.home.title'), 'text' => lang('App.home.empty')], ['saveData' => false]) ?>
<?= $this->endSection() ?>
