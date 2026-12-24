<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <p class="text-body-secondary mb-1"><?= esc($preview['server_name']) ?></p>
    <h1 class="h3 mb-3"><?= esc(lang('Access.invite.pageTitle', [$preview['server_name']])) ?></h1>
    <p class="fs-5"><?= esc(lang('Access.invite.simple')) ?></p>
    <ol class="pms-steps ps-3 mb-3">
        <li><strong><?= esc(lang('Access.invite.step1')) ?></strong> <?= esc(lang('Access.invite.step1More')) ?></li>
        <li><strong><?= esc(lang('Access.invite.step2')) ?></strong> <?= esc(lang('Access.invite.step2More')) ?></li>
        <li><strong><?= esc(lang('Access.invite.step3')) ?></strong> <?= esc(lang('Access.invite.step3More')) ?></li>
    </ol>
    <p class="mb-1"><?= esc(lang('Access.invite.pageIntro')) ?></p>
    <ul>
        <?php foreach ($preview['grants_summary'] as $line): ?>
            <li dir="auto"><?= esc($line) ?></li>
        <?php endforeach ?>
    </ul>
    <p class="small text-body-secondary">
        <?= $preview['expires_at'] === null ? esc(lang('Access.invite.never')) : lang_time('Access.invite.validUntil', $preview['expires_at']) ?>
    </p>
    <h2 class="h5"><?= esc(lang('Access.invite.stepNow')) ?></h2>
    <form method="post" action="/invite/<?= esc($token, 'attr') ?>">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label fw-semibold" for="email"><?= esc(lang('Access.invite.emailLabel')) ?></label>
            <input class="form-control" id="email" name="email" type="email" maxlength="254" required autofocus
                   autocomplete="email" autocapitalize="none" spellcheck="false" inputmode="email"
                   value="<?= esc($email, 'attr') ?>" aria-describedby="email-help">
            <div class="form-text" id="email-help">
                <?= esc(isset($preview['email_hint']) ? lang('Access.invite.emailHintFor', [$preview['email_hint']]) : lang('Access.invite.emailHelp')) ?>
            </div>
        </div>
        <?= view('Modules\Access\Views\_captcha', ['captcha' => $captcha], ['saveData' => false]) ?>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Access.invite.sendMe')) ?></button>
    </form>
    <p class="mt-3 mb-1 small text-body-secondary"><?= esc(lang('Access.invite.noPassword')) ?></p>
    <p class="mb-0 small text-body-secondary"><?= esc(lang('Access.invite.noSession')) ?></p>
</div>
<?= $this->endSection() ?>
