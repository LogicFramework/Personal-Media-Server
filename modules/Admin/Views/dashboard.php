<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.web.title')) ?></h1>
<?php if ($setupOpen): ?>
    <p class="alert alert-info" role="status"><?= esc(lang('Admin.setup.banner')) ?> <a href="/admin/setup"><?= esc(lang('Admin.setup.open')) ?></a></p>
<?php endif ?>
<section class="pms-panel">
    <dl class="pms-stats">
        <div><dt><a href="/admin/users"><?= esc(lang('Admin.overview.accounts')) ?></a></dt><dd><?= (int) $accounts ?></dd></div>
        <div><dt><a href="/admin/streams"><?= esc(lang('Admin.overview.streams')) ?></a></dt><dd><?= (int) $streams ?></dd></div>
        <div><dt><a href="/admin/jobs"><?= esc(lang('Admin.overview.waiting')) ?></a></dt><dd><?= (int) $waiting ?></dd></div>
        <div class="<?= $failed > 0 ? 'pms-attention' : '' ?>">
            <dt><a href="/admin/jobs?status=failed"><?= esc(lang('Admin.overview.failed')) ?></a></dt><dd><?= (int) $failed ?></dd>
        </div>
        <div class="<?= $problems !== null && $problems > 0 ? 'pms-attention' : '' ?>">
            <dt><a href="/admin/health"><?= esc(lang('Admin.overview.problems')) ?></a></dt>
            <dd><?= $problems === null ? esc(lang('Admin.overview.unchecked')) : (int) $problems ?></dd>
        </div>
    </dl>
</section>
<?= $this->endSection() ?>
