<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.health.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.health.help')) ?></p>
<?php if (! $worker): ?>
    <p class="alert alert-danger" role="alert"><?= esc(lang('Admin.health.noWorker')) ?></p>
<?php endif ?>
<?php if ($requested): ?>
    <p class="alert alert-info" role="status"><?= esc(lang('Admin.health.waiting')) ?></p>
<?php endif ?>
<section class="pms-panel">
    <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
        <p class="mb-0 me-auto">
            <?php if ($report === null): ?>
                <?= esc(lang('Admin.health.never')) ?>
            <?php else: ?>
                <?= esc(lang('Admin.health.checked')) ?> <span dir="ltr"><?= esc(gmdate('Y-m-d H:i', $report['checkedAt']) . ' UTC') ?></span>
            <?php endif ?>
        </p>
        <form method="post" action="/admin/health">
            <?= csrf_field() ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.health.run')) ?></button>
        </form>
    </div>
    <?php if ($report !== null): ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($report['results'] as $result): ?>
                <li class="list-group-item d-flex align-items-start gap-2 px-0">
                    <span class="pms-tag <?= ['ok' => 'pms-tag-ok', 'warning' => 'pms-tag-warning', 'failed' => 'pms-tag-danger'][$result->status->value] ?? '' ?>"><?= esc(lang('Admin.health.statuses.' . $result->status->value)) ?></span>
                    <div class="flex-grow-1 overflow-hidden">
                        <strong class="d-block" dir="auto"><?= esc($result->name) ?></strong>
                        <span class="small text-body-secondary text-break" dir="auto"><?= esc($result->detail) ?></span>
                    </div>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
