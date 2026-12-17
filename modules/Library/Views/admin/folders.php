<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => 'folders'], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<a class="pms-back" href="/libraries"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Library.web.title')) ?></a>
<h1 class="h3"><?= esc(lang('Library.web.access')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Library.web.accessHelp')) ?></p>

<div class="row g-3 align-items-start">
<div class="col-lg-6">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Library.web.grants')) ?></h2>
        <?php if ($grants === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Library.web.noGrants')) ?></p>
        <?php endif ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($grants as $grant): ?>
                <li class="list-group-item px-0">
                    <span class="pms-folder-row">
                        <?= icon('folder') ?>
                        <span>
                            <strong class="d-block" dir="auto"><?= esc($usernames[$grant->userId] ?? '') ?></strong>
                            <span class="d-block small text-body-secondary text-break" dir="ltr"><?= esc($grant->label()) ?></span>
                        </span>
                    </span>
                    <details>
                        <summary class="small text-danger"><?= esc(lang('Library.web.revoke')) ?></summary>
                        <form method="post" action="/admin/folders/<?= $grant->id ?>/delete" class="mt-2">
                            <?= csrf_field() ?>
                            <p class="small"><?= esc(lang('Library.web.revokeWarning')) ?></p>
                            <?= $password('revoke-' . $grant->id) ?>
                            <button class="btn btn-sm btn-danger" type="submit"><?= esc(lang('Library.web.revoke')) ?></button>
                        </form>
                    </details>
                </li>
            <?php endforeach ?>
        </ul>
    </section>
</div>

<div class="col-lg-6">
    <section class="pms-panel">
        <h2 class="h5"><?= esc(lang('Library.web.grant')) ?></h2>
        <?php if ($members === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Library.web.noMembers')) ?></p>
        <?php else: ?>
            <?= view('Modules\Library\Views\libraries\picker', ['address' => $address, 'starts' => $starts, 'folder' => $folder, 'hasRoots' => $hasRoots], ['saveData' => false]) ?>
            <?php if ($folder !== null): ?>
                <form method="post" action="/admin/folders">
                    <?= csrf_field() ?>
                    <input type="hidden" name="root" value="<?= esc($folder['root'], 'attr') ?>">
                    <input type="hidden" name="path" value="<?= esc($folder['path'], 'attr') ?>">
                    <div class="mb-3">
                        <label class="form-label" for="account"><?= esc(lang('Library.web.account')) ?></label>
                        <select class="form-select" id="account" name="account" required>
                            <?php foreach ($members as $member): ?>
                                <option value="<?= $member['id'] ?>"><?= esc($member['username']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <?= $password('grant') ?>
                    <button class="btn btn-primary" type="submit"><?= esc(lang('Library.web.grantThis')) ?></button>
                </form>
            <?php endif ?>
        <?php endif ?>
    </section>
</div>
</div>
<?= $this->endSection() ?>
