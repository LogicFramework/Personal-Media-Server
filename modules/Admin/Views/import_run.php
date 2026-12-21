<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$busy    = in_array($run['status'], ['connecting', 'previewing', 'importing'], true);
$report  = $run['result'] ?? $run['preview'];
$columns = ['movies', 'episodes', 'resumed', 'kept', 'tooShort', 'hidden', 'unmatched'];
$keys    = ['tooShort' => 'too_short'];
?>
<h1 class="h3"><?= esc(lang('Admin.import.title')) ?></h1>
<p class="text-body-secondary">
    <?= esc(lang('Admin.import.sources.' . $run['source'])) ?> · <span dir="ltr"><?= esc($run['host']) ?></span>
    · <?= esc(lang('Admin.import.started', [$run['created_at']])) ?>
    · <span class="badge text-bg-secondary"><?= esc(lang('Admin.import.statuses.' . $run['status'])) ?></span>
</p>
<?php if (! $worker && $busy): ?>
    <p class="alert alert-danger" role="alert"><?= esc(lang('Admin.import.noWorker')) ?></p>
<?php endif ?>
<?php if ($busy): ?>
    <p class="alert alert-info" role="status"><?= esc(lang('Admin.import.working')) ?></p>
<?php endif ?>
<?php if ($run['status'] === 'failed'): ?>
    <?php
    // Stored errors are a status ("HTTP 401") or one of a few words, never an address or a key.
    $error = (string) ($run['error'] ?? 'error');
    $known = ['expired', 'unreachable', 'invalid answer', 'no key', 'error'];
    ?>
    <p class="alert alert-danger" role="alert"><?= esc(lang('Admin.import.error', [in_array($error, $known, true) ? lang('Admin.import.errors.' . $error) : $error])) ?></p>
<?php endif ?>

<?php if (in_array($run['status'], ['connected', 'previewed'], true) && $run['has_key']): ?>
    <section class="pms-panel mb-3" aria-labelledby="import-map-title">
        <h2 class="h5" id="import-map-title"><?= esc(lang('Admin.import.mapTitle')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('Admin.import.mapHelp')) ?></p>
        <form method="post" action="/admin/import/<?= (int) $run['id'] ?>/preview">
            <?= csrf_field() ?>
            <?php foreach ($run['users'] as $index => $user): ?>
                <?php
                $chosen = $run['mapping'][$user['id']] ?? null;
                // A first guess: the account of the same name.
                foreach ($chosen === null ? $accounts : [] as $account) {
                    if (mb_strtolower($account['username']) === mb_strtolower($user['name'])) {
                        $chosen = $account['id'];
                    }
                }
                ?>
                <div class="row g-2 align-items-center mb-2">
                    <label class="col-sm-4 col-form-label" for="import-map-<?= (int) $index ?>" dir="auto"><?= esc($user['name'] === '' ? $user['id'] : $user['name']) ?></label>
                    <div class="col-sm-8">
                        <select class="form-select" id="import-map-<?= (int) $index ?>" name="map[<?= esc($user['id'], 'attr') ?>]">
                            <option value="0"><?= esc(lang('Admin.import.skip')) ?></option>
                            <?php foreach ($accounts as $account): ?>
                                <option value="<?= (int) $account['id'] ?>" <?= $chosen === $account['id'] ? 'selected' : '' ?>><?= esc($account['username']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                </div>
            <?php endforeach ?>
            <button class="btn <?= $run['status'] === 'previewed' ? 'btn-outline-secondary' : 'btn-primary' ?>" type="submit">
                <?= esc(lang($run['status'] === 'previewed' ? 'Admin.import.previewAgain' : 'Admin.import.preview')) ?>
            </button>
        </form>
    </section>
<?php endif ?>

<?php if ($report !== null): ?>
    <section class="pms-panel mb-3" aria-labelledby="import-report-title">
        <h2 class="h5" id="import-report-title"><?= esc(lang($run['result'] !== null ? 'Admin.import.resultTitle' : 'Admin.import.previewTitle')) ?></h2>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead>
                    <tr>
                        <th scope="col"><?= esc(lang('Admin.import.columns.person')) ?></th>
                        <th scope="col"><?= esc(lang('Admin.import.columns.account')) ?></th>
                        <?php foreach ($columns as $column): ?>
                            <th scope="col" class="text-end"><?= esc(lang('Admin.import.columns.' . $column)) ?></th>
                        <?php endforeach ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['users'] ?? [] as $user): ?>
                        <tr>
                            <td dir="auto"><?= esc((string) ($user['source_name'] ?? '')) ?></td>
                            <td dir="auto"><?= esc((string) ($user['account_name'] ?? '')) ?></td>
                            <?php foreach ($columns as $column): ?>
                                <td class="text-end"><?= (int) ($user[$keys[$column] ?? $column] ?? 0) ?></td>
                            <?php endforeach ?>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
        <p class="small text-body-secondary"><?= esc(lang('Admin.import.resultNote')) ?></p>
        <?php if ($run['status'] === 'previewed' && $run['has_key']): ?>
            <form method="post" action="/admin/import/<?= (int) $run['id'] ?>/run">
                <?= csrf_field() ?>
                <p class="small text-body-secondary"><?= esc(lang('Admin.import.runHelp')) ?></p>
                <?= $needsPassword ? view('components/password-confirm', ['prefix' => 'import-run'], ['saveData' => false]) : '' ?>
                <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.import.run')) ?></button>
            </form>
        <?php endif ?>
    </section>
    <?php $unmatched = is_array($report['unmatched'] ?? null) ? $report['unmatched'] : []; ?>
    <?php if ($unmatched !== []): ?>
        <section class="pms-panel mb-3" aria-labelledby="import-unmatched-title">
            <h2 class="h5" id="import-unmatched-title"><?= esc(lang('Admin.import.unmatchedTitle', [(int) ($report['unmatched_total'] ?? count($unmatched))])) ?></h2>
            <p class="text-body-secondary"><?= esc(lang('Admin.import.unmatchedHelp')) ?></p>
            <?php if ((int) ($report['unmatched_total'] ?? 0) > count($unmatched)): ?>
                <p class="small"><?= esc(lang('Admin.import.unmatchedMore', [count($unmatched)])) ?></p>
            <?php endif ?>
            <p><a class="btn btn-outline-secondary btn-sm" href="/admin/import/<?= (int) $run['id'] ?>/not-found" download><?= esc(lang('Admin.import.download')) ?></a></p>
            <details>
                <summary><?= esc(lang('Admin.import.columns.unmatched')) ?></summary>
                <ul class="small mt-2 mb-0">
                    <?php foreach ($unmatched as $title): ?>
                        <li dir="auto"><?= esc((string) $title) ?></li>
                    <?php endforeach ?>
                </ul>
            </details>
        </section>
    <?php endif ?>
<?php endif ?>

<?php if (in_array($run['status'], ['connecting', 'connected', 'previewing', 'previewed'], true)): ?>
    <form method="post" action="/admin/import/<?= (int) $run['id'] ?>/cancel">
        <?= csrf_field() ?>
        <button class="btn btn-outline-danger" type="submit"><?= esc(lang('Admin.import.cancel')) ?></button>
    </form>
<?php endif ?>
<?= $this->endSection() ?>
