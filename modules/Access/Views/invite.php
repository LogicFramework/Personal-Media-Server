<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <p class="text-body-secondary mb-1"><?= esc($preview['server_name']) ?></p>
    <h1 class="h3 mb-3"><?= esc(lang('Access.invite.pageTitle', [$preview['server_name']])) ?></h1>
    <p><?= esc(lang('Access.invite.pageIntro')) ?></p>
    <ul>
        <?php foreach ($preview['grants_summary'] as $line): ?>
            <li dir="auto"><?= esc($line) ?></li>
        <?php endforeach ?>
    </ul>
    <p class="small text-body-secondary">
        <?= esc($preview['expires_at'] === null ? lang('Access.invite.never') : lang('Access.invite.validUntil', [$preview['expires_at']])) ?>
    </p>
    <form method="post" action="/invite/<?= esc($token, 'attr') ?>">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="email"><?= esc(lang('Access.login.email')) ?></label>
            <input class="form-control" id="email" name="email" type="email" maxlength="254" required autofocus
                   autocomplete="email" autocapitalize="none" spellcheck="false" inputmode="email"
                   value="<?= esc($email, 'attr') ?>" aria-describedby="email-help">
            <div class="form-text" id="email-help">
                <?= esc(isset($preview['email_hint']) ? lang('Access.invite.emailHintFor', [$preview['email_hint']]) : lang('Access.invite.emailHelp')) ?>
            </div>
        </div>
        <?= view('Modules\Access\Views\_captcha', ['captcha' => $captcha], ['saveData' => false]) ?>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Access.login.sendCode')) ?></button>
    </form>
    <p class="mt-3 mb-0 small text-body-secondary"><?= esc(lang('Access.invite.noSession')) ?></p>
</div>
<?= $this->endSection() ?>
