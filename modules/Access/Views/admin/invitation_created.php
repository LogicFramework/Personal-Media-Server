<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<div class="pms-panel">
    <h1 class="h3"><?= esc(lang($resent ? 'AccessAdmin.created.resentTitle' : 'AccessAdmin.created.title')) ?></h1>

    <?php if ($kind === 'email'): ?>
        <?php if ($sent): ?>
            <div class="alert alert-success" role="status"><?= esc(lang('AccessAdmin.created.sent', [$email])) ?></div>
        <?php else: ?>
            <div class="alert alert-warning" role="alert">
                <strong class="d-block"><?= esc(lang('AccessAdmin.created.notSent', [$email])) ?></strong>
                <?= esc(lang('Access.mail.failure.' . ($failure ?? 'unknown'))) ?>
                <span class="d-block mt-1"><?= esc(lang('AccessAdmin.created.copyInstead')) ?></span>
                <a class="alert-link" href="/admin/mail"><?= esc(lang('AccessAdmin.created.checkMail')) ?></a>
            </div>
        <?php endif ?>
        <?php if ($resent): ?>
            <p class="text-body-secondary"><?= esc(lang('AccessAdmin.created.oldLinkDead')) ?></p>
        <?php endif ?>
    <?php else: ?>
        <p class="text-body-secondary"><?= esc(lang('AccessAdmin.created.linkIntro')) ?></p>
    <?php endif ?>

    <div class="mb-3">
        <label class="form-label" for="invite-url"><?= esc(lang('AccessAdmin.created.link')) ?></label>
        <div class="input-group">
            <input class="form-control" id="invite-url" type="text" readonly value="<?= esc($url, 'attr') ?>" dir="ltr" data-select-on-focus
                   aria-describedby="invite-url-help">
            <button class="btn btn-primary" type="button" data-copy="#invite-url" data-copy-status="#copy-status"
                    data-copied="<?= esc(lang('AccessAdmin.created.copied'), 'attr') ?>" data-copy-failed="<?= esc(lang('AccessAdmin.created.copyFailed'), 'attr') ?>">
                <?= esc(lang('AccessAdmin.created.copy')) ?>
            </button>
        </div>
        <div class="form-text" id="invite-url-help"><?= esc(lang('AccessAdmin.created.onlyOnce')) ?></div>
        <p class="small mb-0" id="copy-status" role="status" aria-live="polite"></p>
    </div>

    <div class="alert alert-info" role="note"><?= esc(lang('AccessAdmin.review.neverSignsIn')) ?></div>
    <a class="btn btn-quiet" href="/admin/invitations"><?= esc(lang('AccessAdmin.created.back')) ?></a>
</div>
<?= $this->endSection() ?>
