<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel">
    <?= view('Modules\Admin\Views\welcome\header', ['number' => $number, 'heading' => lang('Admin.welcome.ready.title'), 'intro' => lang('Admin.welcome.ready.intro')], ['saveData' => false]) ?>

    <h2 class="h6 text-body-secondary"><?= esc(lang('Admin.welcome.ready.now')) ?></h2>
    <p class="fw-semibold" role="status" data-welcome-activity data-url="/admin/jobs/status"><?= esc($activity['summary']) ?></p>
    <?php if ($libraries === []): ?>
        <p><a href="/welcome/library"><?= esc(lang('Admin.welcome.ready.noLibrary')) ?></a></p>
    <?php endif ?>

    <h2 class="h6 text-body-secondary mt-4"><?= esc(lang('Admin.welcome.ready.checks')) ?></h2>
    <?php if (! $checked): ?>
        <p><?= esc(lang('Admin.welcome.ready.checking')) ?> <a href="/admin/health"><?= esc(lang('Admin.welcome.ready.openChecks')) ?></a></p>
    <?php elseif ($problems === []): ?>
        <p><?= esc(lang('Admin.welcome.ready.noProblems')) ?></p>
    <?php else: ?>
        <ul class="list-group list-group-flush mb-3">
            <?php foreach ($problems as $result): ?>
                <li class="list-group-item d-flex align-items-start gap-2 px-0">
                    <span class="pms-tag <?= $result->status->value === 'failed' ? 'pms-tag-danger' : 'pms-tag-warning' ?>"><?= esc(lang('Admin.health.statuses.' . $result->status->value)) ?></span>
                    <div class="flex-grow-1 overflow-hidden">
                        <strong class="d-block" dir="auto"><?= esc($result->name) ?></strong>
                        <span class="small text-body-secondary text-break" dir="auto"><?= esc($result->detail) ?></span>
                    </div>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>

    <h2 class="h6 text-body-secondary mt-4"><?= esc(lang('Admin.welcome.ready.next')) ?></h2>
    <ul>
        <li><a href="/admin/mail"><?= esc(lang('Admin.welcome.ready.invite')) ?></a></li>
        <li><a href="/admin"><?= esc(lang('Admin.welcome.ready.admin')) ?></a></li>
    </ul>

    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-quiet" href="<?= esc($back, 'attr') ?>"><?= esc(lang('Admin.welcome.back')) ?></a>
        <form method="post" action="/welcome/finish">
            <?= csrf_field() ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.welcome.ready.finish')) ?></button>
        </form>
    </div>
</div>
<script type="module" src="<?= esc(asset('/assets/js/welcome-ready.js'), 'attr') ?>"></script>
<?= $this->endSection() ?>
