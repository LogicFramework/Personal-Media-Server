<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$when   = static fn (int $time): string => gmdate('Y-m-d H:i', $time) . ' UTC';
$filter = $status === null ? '' : 'status=' . $status->value . '&';
?>
<h1 class="h3"><?= esc(lang('Admin.jobs.title')) ?></h1>
<div data-activity-panel data-url="/admin/jobs/status?panel=1">
    <?= view('Modules\Admin\Views\activity_panel', ['activity' => $activity], ['saveData' => false]) ?>
</div>
<nav class="d-flex flex-wrap gap-2 mb-3" aria-label="<?= esc(lang('Admin.jobs.filter'), 'attr') ?>">
    <a class="btn btn-sm <?= $status === null ? 'btn-primary' : 'btn-quiet' ?>" href="/admin/jobs" <?= $status === null ? 'aria-current="page"' : '' ?>>
        <?= esc(lang('Admin.jobs.all')) ?> (<?= array_sum($counts) ?>)
    </a>
    <?php foreach ($counts as $name => $count): ?>
        <a class="btn btn-sm <?= $status?->value === $name ? 'btn-primary' : 'btn-quiet' ?>" href="/admin/jobs?status=<?= esc($name, 'url') ?>"
           <?= $status?->value === $name ? 'aria-current="page"' : '' ?>><?= esc(lang('Admin.jobs.statuses.' . $name)) ?> (<?= (int) $count ?>)</a>
    <?php endforeach ?>
</nav>

<?php if ($status?->value === 'failed' && $counts['failed'] > 0): ?>
    <div class="d-flex flex-wrap align-items-start gap-2 mb-3">
        <form method="post" action="/admin/jobs/failed/retry">
            <?= csrf_field() ?>
            <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Admin.jobs.retryAll', [$counts['failed']])) ?></button>
        </form>
        <details class="pms-confirm">
            <summary class="btn btn-sm btn-outline-danger"><?= esc(lang('Admin.jobs.deleteAll')) ?></summary>
            <form class="d-flex flex-wrap align-items-center gap-2 mt-2" method="post" action="/admin/jobs/failed/delete">
                <?= csrf_field() ?>
                <span class="small"><?= esc(lang('Admin.jobs.deleteAllHelp', [$counts['failed']])) ?></span>
                <button class="btn btn-sm btn-danger" type="submit"><?= esc(lang('Admin.jobs.deleteAllConfirm')) ?></button>
            </form>
        </details>
    </div>
<?php endif ?>

<section class="pms-panel mb-3">
    <?php if ($jobs === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Admin.jobs.none')) ?></p>
    <?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($jobs as $entry): ?>
            <?php $job = $entry['job'] ?>
            <li class="list-group-item px-0">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <strong class="me-auto text-break" dir="auto">#<?= $job->id ?> <?= esc($entry['name']) ?></strong>
                    <span class="pms-tag <?= ['done' => 'pms-tag-ok', 'failed' => 'pms-tag-danger', 'running' => 'pms-tag-warning'][$job->status->value] ?? '' ?>"><?= esc(lang('Admin.jobs.statuses.' . $job->status->value)) ?></span>
                    <?php if ($job->status->value === 'running'): ?>
                        <span class="pms-tag"><?= $job->progress ?>%</span>
                    <?php endif ?>
                </div>
                <p class="small text-body-secondary mb-1">
                    <?= esc(lang('Admin.jobs.attempts', [(string) $job->attempts, (string) $job->maxAttempts])) ?>
                    · <?= esc(lang('Admin.jobs.created')) ?> <span dir="ltr"><?= esc($when($entry['createdAt'])) ?></span>
                    · <?= esc(lang('Admin.jobs.updated')) ?> <span dir="ltr"><?= esc($when($entry['updatedAt'])) ?></span>
                </p>
                <?php if ($entry['details'] !== []): ?>
                    <p class="small text-break mb-1" dir="auto"><?= esc(implode(' · ', $entry['details'])) ?></p>
                <?php endif ?>
                <?php if ((string) $job->error !== ''): ?>
                    <span class="pms-log text-break d-block mb-2" dir="auto" tabindex="0"><?= esc((string) $job->error) ?></span>
                <?php endif ?>
                <?php if ($job->status->value === 'failed' || $job->status->value === 'cancelled'): ?>
                    <form method="post" action="/admin/jobs/<?= $job->id ?>/retry">
                        <?= csrf_field() ?>
                        <button class="btn btn-sm btn-quiet" type="submit"><?= esc(lang('Admin.jobs.retry')) ?></button>
                    </form>
                <?php elseif ($job->status->value === 'queued' || ($job->status->value === 'running' && ! $job->cancelRequested)): ?>
                    <form method="post" action="/admin/jobs/<?= $job->id ?>/cancel">
                        <?= csrf_field() ?>
                        <button class="btn btn-sm btn-outline-danger" type="submit"><?= esc(lang('Admin.jobs.cancel')) ?></button>
                    </form>
                <?php elseif ($job->cancelRequested && $job->status->value === 'running'): ?>
                    <p class="small mb-0"><?= esc(lang('Admin.jobs.cancelRequested')) ?></p>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
    <?php if ($number > 1 || $hasMore): ?>
        <nav class="d-flex gap-2 mt-3" aria-label="<?= esc(lang('Admin.jobs.pages'), 'attr') ?>">
            <?php if ($number > 1): ?>
                <a class="btn btn-sm btn-quiet" href="/admin/jobs?<?= esc($filter, 'attr') ?>page=<?= $number - 1 ?>"><?= esc(lang('Admin.jobs.newer')) ?></a>
            <?php endif ?>
            <?php if ($hasMore): ?>
                <a class="btn btn-sm btn-quiet ms-auto" href="/admin/jobs?<?= esc($filter, 'attr') ?>page=<?= $number + 1 ?>"><?= esc(lang('Admin.jobs.older')) ?></a>
            <?php endif ?>
        </nav>
    <?php endif ?>
</section>

<section class="pms-panel">
    <h2 class="h5"><?= esc(lang('Admin.jobs.scans')) ?></h2>
    <?php if ($scans === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Admin.jobs.noScans')) ?></p>
    <?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($scans as $scan): ?>
            <li class="list-group-item px-0">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <a class="me-auto text-break" href="/libraries/<?= (int) $scan['library_id'] ?>" dir="auto"><?= esc($scan['library_name']) ?></a>
                    <span class="small text-body-secondary" dir="ltr"><?= esc($when((int) $scan['started_epoch'])) ?></span>
                    <span class="pms-tag <?= in_array($scan['status'], ['failed', 'incomplete'], true) ? 'pms-tag-warning' : '' ?>"><?= esc(lang('Admin.jobs.runs.' . $scan['status'])) ?></span>
                </div>
                <p class="small text-body-secondary mb-0">
                    <?= esc(lang('Admin.jobs.counts', array_map(
                        static fn (string $column): string => (string) $scan[$column],
                        ['files_seen', 'files_added', 'files_changed', 'files_moved', 'files_missing', 'errors'],
                    ))) ?>
                </p>
                <?php if ((string) $scan['message'] !== ''): ?>
                    <span class="pms-log text-break d-block" dir="auto" tabindex="0"><?= esc((string) $scan['message']) ?></span>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
</section>
<?= $this->endSection() ?>
