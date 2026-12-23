<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?php
$base     = '/libraries/' . $library->id;
$counts   = $overview['counts'];
$run      = $overview['lastRun'];
$total    = array_sum($counts);
$password = static fn (string $prefix): string => $needsPassword
    ? view('components/password-confirm', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<a class="pms-back" href="/libraries"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Library.web.title')) ?></a>
<div class="pms-page-head">
    <span class="pms-symbol"><?= icon($library->kind->value === 'shows' ? 'tv' : 'movie') ?></span>
    <div>
        <h1 class="h3 mb-0 text-break" dir="auto"><?= esc($library->name) ?></h1>
        <p class="small text-body-secondary mb-0">
            <?= esc(isset($owners[$library->ownerUserId]) ? lang('Library.web.ownedBy', [$owners[$library->ownerUserId]]) : lang('Library.web.serverLibrary')) ?>
        </p>
    </div>
    <span class="pms-tag"><?= esc(lang('Library.web.kinds.' . $library->kind->value)) ?></span>
    <?php if (! $library->enabled): ?>
        <span class="pms-tag pms-tag-warning"><?= esc(lang('Library.web.disabled')) ?></span>
    <?php endif ?>
</div>

<div class="row g-3 align-items-start">
<div class="<?= $manages ? 'col-lg-7' : 'col-12' ?>">
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Library.web.files')) ?></h2>
    <dl class="pms-stats">
        <?php foreach (['present', 'missing', 'error'] as $status): ?>
            <div class="<?= $status !== 'present' && ($counts[$status] ?? 0) > 0 ? 'pms-attention' : '' ?>">
                <dt><?= esc(lang('Library.web.statuses.' . $status)) ?></dt>
                <dd><?= (int) ($counts[$status] ?? 0) ?></dd>
            </div>
        <?php endforeach ?>
    </dl>
    <?php if ($overview['scanning']): ?>
        <p class="alert alert-info" role="status"><?= esc(lang('Library.web.scanning')) ?></p>
    <?php elseif ($run !== null): ?>
        <p class="small text-body-secondary">
            <?= esc(lang('Library.web.lastScan')) ?>
            <span dir="ltr"><?= esc(substr((string) $run['started_at'], 0, 16)) ?></span>
            <?= esc(lang('Library.web.runs.' . $run['status'])) ?>
            <?php if ($manages && ! \App\Support\Demo::on() && (string) $run['message'] !== ''): ?>
                <span class="pms-log text-break" dir="auto" tabindex="0"><?= esc((string) $run['message']) ?></span>
            <?php endif ?>
        </p>
    <?php else: ?>
        <p class="small text-body-secondary"><?= esc(lang('Library.web.neverScanned')) ?></p>
    <?php endif ?>

    <?php if ($manages && $library->enabled): ?>
        <form method="post" action="<?= $base ?>/scan">
            <?= csrf_field() ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Library.web.scan')) ?></button>
            <?php if ($overview['folders'] !== []): ?>
                <details class="mt-2">
                    <summary class="small"><?= esc(lang('Library.web.acceptEmpty')) ?></summary>
                    <fieldset class="mt-2">
                        <legend class="small text-body-secondary fs-6"><?= esc(lang('Library.web.acceptEmptyHelp')) ?></legend>
                        <?php foreach ($overview['folders'] as $folder): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="empty-<?= $folder->id ?>" name="accept_empty[]" value="<?= $folder->id ?>">
                                <label class="form-check-label text-break" for="empty-<?= $folder->id ?>" dir="ltr"><?= esc($folder->label()) ?></label>
                            </div>
                        <?php endforeach ?>
                    </fieldset>
                </details>
            <?php endif ?>
        </form>
    <?php endif ?>

    <?php if ($total > 0): ?>
        <form method="get" action="<?= $base ?>" class="d-flex gap-2 mt-3" role="search">
            <label class="visually-hidden" for="q"><?= esc(lang('Library.web.searchFiles')) ?></label>
            <input class="form-control" id="q" name="q" type="search" maxlength="100" dir="auto"
                   placeholder="<?= esc(lang('Library.web.searchFiles'), 'attr') ?>" value="<?= esc($search, 'attr') ?>">
            <button class="btn btn-quiet flex-shrink-0" type="submit"><?= esc(lang('Library.web.searchButton')) ?></button>
        </form>
        <?php if ($search !== ''): ?>
            <p class="small text-body-secondary mt-2 mb-0">
                <?= esc(lang('Library.web.matching', [(string) $overview['matching']])) ?>
                <a href="<?= $base ?>"><?= esc(lang('Library.web.allFiles')) ?></a>
            </p>
        <?php endif ?>
    <?php endif ?>

    <?php if ($overview['files'] !== []): ?>
        <ul class="list-group list-group-flush mt-3">
            <?php foreach ($overview['files'] as $file): ?>
                <li class="list-group-item d-flex gap-2 px-0">
                    <span class="me-auto text-break" dir="auto"><?= esc($file['relative_path']) ?></span>
                    <?php if ($file['status'] !== 'present'): ?>
                        <span class="pms-tag pms-tag-warning align-self-start"><?= esc(lang('Library.web.statuses.' . $file['status'])) ?></span>
                    <?php elseif ($file['playable']): ?>
                        <a class="btn btn-sm btn-quiet align-self-start flex-shrink-0" href="/play/<?= (int) $file['id'] ?>"
                           aria-label="<?= esc(lang('Library.web.playFile', [$file['relative_path']]), 'attr') ?>"><?= icon('play') ?><span class="d-none d-sm-inline"><?= esc(lang('Library.web.play')) ?></span></a>
                    <?php endif ?>
                    <?php if ($isAdmin && $file['status'] === 'present'): ?>
                        <a class="btn btn-sm btn-quiet align-self-start flex-shrink-0" href="/admin/playback-check/<?= (int) $file['id'] ?>"
                           aria-label="<?= esc(lang('Admin.playbackCheck.linkLabel', [$file['relative_path']]), 'attr') ?>"><?= esc(lang('Admin.playbackCheck.link')) ?></a>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
        <?php if ($overview['pages'] > 1): ?>
            <?php $link = static fn (int $page): string => $base . '?' . http_build_query(($search === '' ? [] : ['q' => $search]) + ['page' => $page]) ?>
            <nav class="d-flex flex-wrap align-items-center gap-2 mt-3" aria-label="<?= esc(lang('Library.web.pages'), 'attr') ?>">
                <?php if ($overview['page'] > 1): ?>
                    <a class="btn btn-sm btn-quiet" href="<?= esc($link($overview['page'] - 1), 'attr') ?>"><?= esc(lang('Library.web.previous')) ?></a>
                <?php endif ?>
                <span class="small text-body-secondary mx-auto"><?= esc(lang('Library.web.pageOf', [(string) $overview['page'], (string) $overview['pages']])) ?></span>
                <?php if ($overview['page'] < $overview['pages']): ?>
                    <a class="btn btn-sm btn-quiet" href="<?= esc($link($overview['page'] + 1), 'attr') ?>"><?= esc(lang('Library.web.next')) ?></a>
                <?php endif ?>
            </nav>
        <?php endif ?>
    <?php endif ?>

    <?php if ($manages && ($counts['missing'] ?? 0) > 0): ?>
        <details class="mt-3">
            <summary><?= esc(lang('Library.web.purge')) ?></summary>
            <form method="post" action="<?= $base ?>/purge-missing" class="mt-2">
                <?= csrf_field() ?>
                <p><?= esc(lang('Library.web.purgeWarning')) ?></p>
                <?= $password('purge') ?>
                <button class="btn btn-danger" type="submit"><?= esc(lang('Library.web.purge')) ?></button>
            </form>
        </details>
    <?php endif ?>
</section>
</div>

<?php if ($manages): ?>
<div class="col-lg-5">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Library.web.folders')) ?></h2>
        <ul class="list-group list-group-flush mb-3">
            <?php foreach ($overview['folders'] as $folder): ?>
                <li class="list-group-item px-0">
                    <span class="pms-folder-row"><?= icon('folder') ?><span class="text-break" dir="ltr"><?= esc($folder->label()) ?></span></span>
                    <details>
                        <summary class="small text-danger"><?= esc(lang('Library.web.removeFolder')) ?></summary>
                        <form method="post" action="<?= $base ?>/folders/<?= $folder->id ?>/delete" class="mt-2">
                            <?= csrf_field() ?>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="entries-<?= $folder->id ?>" name="delete_entries" value="1">
                                <label class="form-check-label" for="entries-<?= $folder->id ?>"><?= esc(lang('Library.web.deleteEntries')) ?></label>
                            </div>
                            <?php if ($needsPassword): ?>
                                <div class="mb-2">
                                    <label class="form-label" for="folder-<?= $folder->id ?>-password"><?= esc(lang('Library.web.passwordForEntries')) ?></label>
                                    <input class="form-control" id="folder-<?= $folder->id ?>-password" name="password" type="password" maxlength="255" autocomplete="current-password">
                                </div>
                            <?php endif ?>
                            <button class="btn btn-sm btn-danger" type="submit"><?= esc(lang('Library.web.removeFolder')) ?></button>
                        </form>
                    </details>
                </li>
            <?php endforeach ?>
        </ul>
        <a class="btn btn-quiet" href="<?= $base ?>/folders/new"><?= icon('plus') ?><?= esc(lang('Library.web.addFolder')) ?></a>
    </section>

    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Library.web.settings')) ?></h2>
        <form method="post" action="<?= $base ?>">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="name"><?= esc(lang('Library.web.name')) ?></label>
                <input class="form-control" id="name" name="name" type="text" maxlength="100" required dir="auto"
                       autocomplete="off" value="<?= esc($library->name, 'attr') ?>">
            </div>
            <div class="mb-3">
                <label class="form-label" for="interval"><?= esc(lang('Library.web.interval')) ?></label>
                <input class="form-control" id="interval" name="interval" type="number" min="5" max="525600" inputmode="numeric"
                       aria-describedby="interval-help" value="<?= esc((string) $library->scanIntervalMinutes, 'attr') ?>">
                <div class="form-text" id="interval-help"><?= esc(lang('Library.web.intervalHelp')) ?></div>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="enabled" name="enabled" value="1" <?= $library->enabled ? 'checked' : '' ?>>
                <label class="form-check-label" for="enabled"><?= esc(lang('Library.web.enabled')) ?></label>
            </div>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Library.web.save')) ?></button>
        </form>
        <?php if ($library->enabled): ?>
            <form method="post" action="<?= $base ?>/kind" class="mt-3">
                <?= csrf_field() ?>
                <label class="form-label" for="kind"><?= esc(lang('Library.web.kind')) ?></label>
                <select class="form-select" id="kind" name="kind" aria-describedby="kind-help">
                    <?php foreach ($kinds as $kind): ?>
                        <option value="<?= esc($kind->value, 'attr') ?>" <?= $library->kind === $kind ? 'selected' : '' ?>><?= esc(lang('Library.web.kinds.' . $kind->value)) ?></option>
                    <?php endforeach ?>
                </select>
                <div class="form-text mb-2" id="kind-help"><?= esc(lang('Library.web.kindHelp')) ?></div>
                <button class="btn btn-quiet" type="submit"><?= esc(lang('Library.web.changeKind')) ?></button>
            </form>
        <?php endif ?>
    </section>

    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Library.web.sharing')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('Library.web.sharingHelp')) ?></p>
        <form method="post" action="<?= $base ?>/sharing">
            <?= csrf_field() ?>
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" id="everyone" name="everyone" value="1" <?= $library->sharedAll ? 'checked' : '' ?>>
                <label class="form-check-label" for="everyone"><?= esc(lang('Library.web.everyone')) ?></label>
            </div>
            <?php foreach ($accounts as $account): ?>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="account-<?= $account['id'] ?>" name="accounts[]"
                           value="<?= $account['id'] ?>" <?= in_array($account['id'], $sharedWith, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="account-<?= $account['id'] ?>" dir="auto"><?= esc($account['username']) ?></label>
                </div>
            <?php endforeach ?>
            <?= $password('sharing') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Library.web.saveSharing')) ?></button>
        </form>
    </section>

    <details class="pms-panel pms-danger mb-3">
        <summary class="text-danger"><?= esc(lang('Library.web.delete')) ?></summary>
        <form method="post" action="<?= $base ?>/delete" class="mt-3">
            <?= csrf_field() ?>
            <p><?= esc(lang('Library.web.deleteWarning')) ?></p>
            <?= $password('delete') ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="confirm-delete" required>
                <label class="form-check-label" for="confirm-delete"><?= esc(lang('Library.web.deleteConfirm')) ?></label>
            </div>
            <button class="btn btn-danger" type="submit"><?= esc(lang('Library.web.delete')) ?></button>
        </form>
    </details>
</div>
<?php endif ?>
</div>
<?= $this->endSection() ?>
