<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/hero', ['item' => $featured], ['saveData' => false]) ?>
<?= view('components/row', ['id' => 'row-continue', 'heading' => lang('Preview.continue'), 'items' => $continue], ['saveData' => false]) ?>
<?= view('components/row', ['id' => 'row-recent', 'heading' => lang('Preview.recent'), 'items' => $recent], ['saveData' => false]) ?>
<?= $this->endSection() ?>

<?= $this->section('dock') ?>
<?= view('components/remote', [], ['saveData' => false]) ?>
<?= $this->endSection() ?>
