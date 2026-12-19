<?php
/**
 * The version, the last check and the buttons. $back is "about" or "admin".
 *
 * @var string|null $running
 * @var string|null $release
 * @var array<string, mixed>|null $last
 */
// A revision is shortened; a release tag (v0.3.0) is shown as it is.
$short  = static fn (?string $ref): string => $ref === null ? '' : (preg_match('/\A[0-9a-f]{40}\z/', $ref) === 1 ? substr($ref, 0, 7) : $ref);
$release ??= null;
$state  = $last['state'] ?? null;
$status = $status ?? null;
$busy   = $pending || ($status['state'] ?? '') === 'running';
?>
<?php if ($busy): ?>
    <meta http-equiv="refresh" content="10">
    <p class="alert alert-info" role="status"><?= esc(lang('Admin.update.working')) ?></p>
<?php elseif ($status !== null && $status['state'] === 'failed'): ?>
    <p class="alert alert-danger" role="alert"><?= esc($status['message']) ?></p>
<?php elseif ($status !== null && $status['state'] === 'done' && $state !== 'available'): ?>
    <p class="alert alert-success" role="status"><?= esc(lang('Admin.update.done', [$short($status['to'])])) ?></p>
<?php endif ?>
<dl class="row mb-3">
    <dt class="col-sm-4"><?= esc(lang('Admin.update.running')) ?></dt>
    <dd class="col-sm-8" dir="ltr"><?= $running === null ? esc(lang('Admin.update.unknownRevision')) : esc(($release !== null ? 'v' . $release . ' · ' : '') . $short($running)) ?></dd>
    <dt class="col-sm-4"><?= esc(lang('Admin.update.latest')) ?></dt>
    <dd class="col-sm-8">
        <?php if ($last === null): ?>
            <?= esc(lang('Admin.update.neverChecked')) ?>
        <?php else: ?>
            <span dir="ltr"><?= esc($short($last['latest'] ?? null)) ?></span>
            <?php if (($last['subject'] ?? '') !== ''): ?><span class="text-body-secondary" dir="auto">· <?= esc($last['subject']) ?></span><?php endif ?>
        <?php endif ?>
    </dd>
    <dt class="col-sm-4"><?= esc(lang('Admin.update.checked')) ?></dt>
    <dd class="col-sm-8" dir="ltr"><?= $last === null ? '–' : esc(gmdate('Y-m-d H:i', (int) $last['checkedAt']) . ' UTC') ?></dd>
</dl>

<?php if ($state === 'available'): ?>
    <p class="alert alert-warning" role="status">
        <?= esc(lang('Admin.update.available')) ?>
        <?php if (($last['behind'] ?? null) !== null && $last['behind'] > 0): ?>
            <?= esc(lang('Admin.update.changes', [(int) $last['behind']])) ?>
        <?php endif ?>
    </p>
<?php elseif ($state === 'current'): ?>
    <p class="alert alert-success" role="status"><?= esc(lang('Admin.update.upToDate')) ?></p>
<?php elseif ($state === 'unknown'): ?>
    <p class="alert alert-secondary" role="status"><?= esc(lang('Admin.update.unknown')) ?></p>
<?php endif ?>
<?php if ($failure !== null): ?>
    <p class="small text-body-secondary"><?= esc(lang('Admin.update.lastFailed')) ?></p>
<?php endif ?>

<div class="d-flex flex-wrap gap-2 align-items-start">
    <form method="post" action="/admin/update/check">
        <?= csrf_field() ?>
        <input type="hidden" name="back" value="<?= esc($back, 'attr') ?>">
        <input type="hidden" name="manual" value="1">
        <button class="btn btn-outline-primary" type="submit"><?= esc(lang('Admin.update.checkNow')) ?></button>
    </form>
    <?php if ($state === 'available'): ?>
        <?php if ($ready && ! $busy): ?>
            <form method="post" action="/admin/update/run" class="d-flex flex-wrap gap-2 align-items-start">
                <?= csrf_field() ?>
                <input type="hidden" name="back" value="<?= esc($back, 'attr') ?>">
                <?php if ($needsPassword): ?>
                    <?= view('Modules\Library\Views\libraries\password', ['prefix' => 'update'], ['saveData' => false]) ?>
                <?php endif ?>
                <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.update.now')) ?></button>
            </form>
        <?php elseif (! $ready): ?>
            <p class="small text-body-secondary mb-0 flex-basis-100"><?= esc(lang('Admin.update.noUpdater')) ?></p>
        <?php endif ?>
    <?php endif ?>
</div>
