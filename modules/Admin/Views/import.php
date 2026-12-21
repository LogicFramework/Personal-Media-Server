<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.import.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.import.help')) ?></p>
<?php if (! $worker): ?>
    <p class="alert alert-danger" role="alert"><?= esc(lang('Admin.import.noWorker')) ?></p>
<?php endif ?>
<section class="pms-panel mb-3" aria-labelledby="import-start-title">
    <h2 class="h5" id="import-start-title"><?= esc(lang('Admin.import.connect')) ?></h2>
    <form method="post" action="/admin/import" autocomplete="off">
        <?= csrf_field() ?>
        <fieldset class="mb-3">
            <legend class="form-label fs-6"><?= esc(lang('Admin.import.source')) ?></legend>
            <?php foreach (\Modules\Admin\Services\Import\WatchImports::SOURCES as $source): ?>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="source" id="import-source-<?= $source ?>" value="<?= $source ?>" required
                           <?= ($old['source'] ?? 'jellyfin') === $source ? 'checked' : '' ?>>
                    <label class="form-check-label" for="import-source-<?= $source ?>"><?= esc(lang('Admin.import.sources.' . $source)) ?></label>
                </div>
            <?php endforeach ?>
        </fieldset>
        <p class="small text-body-secondary"><?= esc(lang('Admin.import.plexNote')) ?></p>
        <div class="mb-3">
            <label class="form-label" for="import-url"><?= esc(lang('Admin.import.url')) ?></label>
            <input class="form-control" id="import-url" name="url" type="url" required maxlength="500" dir="ltr" spellcheck="false"
                   placeholder="http://192.168.1.10:8096" value="<?= esc((string) ($old['url'] ?? ''), 'attr') ?>" aria-describedby="import-url-help">
            <div class="form-text" id="import-url-help"><?= esc(lang('Admin.import.urlHelp')) ?></div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="import-key"><?= esc(lang('Admin.import.key')) ?></label>
            <input class="form-control" id="import-key" name="key" type="password" required maxlength="200" autocomplete="off" dir="ltr" aria-describedby="import-key-help">
            <div class="form-text" id="import-key-help"><?= esc(lang('Admin.import.keyHelp')) ?></div>
        </div>
        <?= $needsPassword ? view('components/password-confirm', ['prefix' => 'import-start'], ['saveData' => false]) : '' ?>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.import.connect')) ?></button>
    </form>
</section>
<section class="pms-panel" aria-labelledby="import-recent-title">
    <h2 class="h5" id="import-recent-title"><?= esc(lang('Admin.import.recent')) ?></h2>
    <?php if ($runs === []): ?>
        <p class="mb-0"><?= esc(lang('Admin.import.none')) ?></p>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($runs as $run): ?>
                <li class="list-group-item px-0 d-flex flex-wrap gap-2 align-items-baseline">
                    <a class="me-auto" href="/admin/import/<?= (int) $run['id'] ?>">
                        <?= esc(lang('Admin.import.sources.' . $run['source'])) ?> · <span dir="ltr"><?= esc($run['host']) ?></span>
                    </a>
                    <span class="small text-body-secondary"><?= esc(lang('Admin.import.started', [$run['created_at']])) ?></span>
                    <span class="badge <?= $run['status'] === 'done' ? 'text-bg-success' : ($run['status'] === 'failed' ? 'text-bg-danger' : 'text-bg-secondary') ?>">
                        <?= esc(lang('Admin.import.statuses.' . $run['status'])) ?>
                    </span>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
