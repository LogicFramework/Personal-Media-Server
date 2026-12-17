<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php $when = static fn (int $time): string => gmdate('Y-m-d H:i', $time) . ' UTC' ?>
<h1 class="h3"><?= esc(lang('Admin.streams.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.streams.help')) ?></p>
<section class="pms-panel">
    <?php if ($sessions === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Admin.streams.none')) ?></p>
    <?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($sessions as $session): ?>
            <li class="list-group-item px-0">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <strong class="me-auto text-break" dir="auto">
                        <?= esc($session['username'] === null ? lang('Admin.streams.trial') : $session['username'] . ' · ' . $session['profile']) ?>
                    </strong>
                    <?php if ($session['inUse']): ?>
                        <span class="pms-tag"><?= esc(lang('Admin.streams.inUse')) ?></span>
                    <?php endif ?>
                    <span class="pms-tag"><?= esc(lang('Admin.streams.modes.' . $session['mode'])) ?></span>
                    <span class="pms-tag"><?= esc(lang('Admin.streams.targets.' . $session['target'])) ?></span>
                    <?php if ($session['status'] !== null): ?>
                        <span class="pms-tag <?= $session['status'] === 'failed' ? 'pms-tag-danger' : '' ?>"><?= esc(lang('Admin.streams.statuses.' . $session['status'])) ?></span>
                    <?php endif ?>
                </div>
                <p class="small text-break mb-1" dir="ltr"><?= esc($session['file']) ?></p>
                <p class="small text-body-secondary mb-2">
                    <?= esc(lang('Admin.streams.started')) ?> <span dir="ltr"><?= esc($when($session['startedAt'])) ?></span>
                    · <?= esc(lang('Admin.streams.seen')) ?> <span dir="ltr"><?= esc($when($session['seenAt'])) ?></span>
                </p>
                <form method="post" action="/admin/streams/<?= esc($session['id'], 'attr') ?>/stop">
                    <?= csrf_field() ?>
                    <button class="btn btn-sm btn-outline-danger" type="submit"><?= icon('stop') ?><?= esc(lang('Admin.streams.stop')) ?></button>
                </form>
            </li>
        <?php endforeach ?>
    </ul>
</section>
<?= $this->endSection() ?>
