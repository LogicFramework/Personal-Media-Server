<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<h1 class="h3"><?= esc(lang('Admin.integrations.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.integrations.help')) ?></p>
<?php if ($message !== null): ?>
    <div class="alert alert-info" role="status"><?= esc($message) ?></div>
<?php endif ?>
<section class="pms-panel mb-3" aria-labelledby="scan-key-title">
    <h2 class="h5" id="scan-key-title"><?= esc(lang('Admin.integrations.key.title')) ?></h2>
    <p class="text-body-secondary"><?= esc(lang('Admin.integrations.key.help')) ?></p>
    <dl class="row mb-3">
        <dt class="col-sm-4"><?= esc(lang('Admin.integrations.key.address')) ?></dt>
        <dd class="col-sm-8 text-break" dir="ltr"><code>POST <?= esc($scanUrl) ?></code></dd>
        <dt class="col-sm-4"><?= esc(lang('Admin.integrations.key.state')) ?></dt>
        <dd class="col-sm-8">
            <?= esc($keyCreatedAt === null ? lang('Admin.integrations.key.none') : lang('Admin.integrations.key.since', [$keyCreatedAt . ' UTC'])) ?>
        </dd>
    </dl>
    <?php if ($newKey !== null): ?>
        <div class="alert alert-success" role="status">
            <label class="form-label fw-semibold" for="integration-key"><?= esc(lang('Admin.integrations.key.new')) ?></label>
            <input class="form-control font-monospace mb-2" id="integration-key" type="text" readonly dir="ltr" autocomplete="off" spellcheck="false"
                   value="<?= esc($newKey, 'attr') ?>" aria-describedby="integration-key-help">
            <p class="form-text mb-0" id="integration-key-help"><?= esc(lang('Admin.integrations.key.once')) ?></p>
        </div>
    <?php endif ?>
    <p class="small text-body-secondary"><?= esc(lang('Admin.integrations.key.how')) ?></p>
    <div class="d-flex flex-wrap gap-3 align-items-start">
        <form method="post" action="/admin/integrations/key">
            <?= csrf_field() ?>
            <?= $password('key-create') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang($keyCreatedAt === null ? 'Admin.integrations.key.create' : 'Admin.integrations.key.replace')) ?></button>
        </form>
        <?php if ($keyCreatedAt !== null): ?>
            <form method="post" action="/admin/integrations/key/revoke">
                <?= csrf_field() ?>
                <?= $password('key-revoke') ?>
                <button class="btn btn-outline-danger" type="submit"><?= esc(lang('Admin.integrations.key.revoke')) ?></button>
            </form>
        <?php endif ?>
    </div>
</section>
<?= $this->endSection() ?>
