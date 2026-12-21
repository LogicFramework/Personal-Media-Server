<?php /** Variables: $entries, $unread. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3 mb-3"><?= esc(lang('Browse.notifications.title')) ?></h1>
<section class="pms-panel">
    <?= view('Modules\Browse\Views\notification-list', ['entries' => $entries, 'unread' => $unread, 'compact' => false], ['saveData' => false]) ?>
</section>
<?= $this->endSection() ?>
