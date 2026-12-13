<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
$e = static fn (mixed $value): string => esc((string) $value, 'attr');
?>
<h1 class="h3"><?= esc(lang('AccessAdmin.mail.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('AccessAdmin.mail.intro')) ?></p>

<div class="row g-3 align-items-start">
<div class="col-lg-7">
    <section class="pms-panel mb-3" aria-labelledby="smtp-title">
        <h2 class="h5" id="smtp-title"><?= esc(lang('AccessAdmin.mail.smtp')) ?></h2>
        <form method="post" action="/admin/mail">
            <?= csrf_field() ?>
            <div class="row g-3 mb-3">
                <div class="col-sm-8">
                    <label class="form-label" for="smtp-host"><?= esc(lang('AccessAdmin.mail.host')) ?></label>
                    <input class="form-control" id="smtp-host" name="host" type="text" maxlength="253" required dir="ltr" autocomplete="off"
                           autocapitalize="none" spellcheck="false" value="<?= $e($mail['host']) ?>">
                </div>
                <div class="col-sm-4">
                    <label class="form-label" for="smtp-port"><?= esc(lang('AccessAdmin.mail.port')) ?></label>
                    <input class="form-control" id="smtp-port" name="port" type="number" inputmode="numeric" min="1" max="65535" required
                           value="<?= $e($mail['port']) ?>">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="smtp-tls"><?= esc(lang('AccessAdmin.mail.tls')) ?></label>
                <select class="form-select" id="smtp-tls" name="tls" aria-describedby="smtp-tls-help">
                    <?php foreach ($tlsModes as $mode): ?>
                        <option value="<?= $mode ?>"<?= $mail['tls'] === $mode ? ' selected' : '' ?>><?= esc(lang('AccessAdmin.mail.tlsModes.' . $mode)) ?></option>
                    <?php endforeach ?>
                </select>
                <div class="form-text" id="smtp-tls-help"><?= esc(lang('AccessAdmin.mail.tlsHelp')) ?></div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="smtp-user"><?= esc(lang('AccessAdmin.mail.username')) ?></label>
                <input class="form-control" id="smtp-user" name="username" type="text" maxlength="255" dir="ltr" autocomplete="off"
                       autocapitalize="none" spellcheck="false" value="<?= $e($mail['username']) ?>">
            </div>
            <div class="mb-3">
                <label class="form-label" for="smtp-password"><?= esc(lang('AccessAdmin.mail.password')) ?></label>
                <input class="form-control" id="smtp-password" name="password" type="password" maxlength="255" autocomplete="new-password"
                       aria-describedby="smtp-password-help">
                <div class="form-text" id="smtp-password-help">
                    <?= esc(lang($mail['has_password'] ? 'AccessAdmin.mail.passwordSaved' : 'AccessAdmin.mail.passwordNone')) ?>
                </div>
                <?php if ($mail['has_password']): ?>
                    <div class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" id="smtp-clear" name="clear_password" value="1">
                        <label class="form-check-label" for="smtp-clear"><?= esc(lang('AccessAdmin.mail.removePassword')) ?></label>
                    </div>
                <?php endif ?>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-sm-6">
                    <label class="form-label" for="smtp-from-name"><?= esc(lang('AccessAdmin.mail.fromName')) ?></label>
                    <input class="form-control" id="smtp-from-name" name="from_name" type="text" maxlength="60" dir="auto" autocomplete="off"
                           value="<?= $e($mail['from_name']) ?>">
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="smtp-from"><?= esc(lang('AccessAdmin.mail.fromEmail')) ?></label>
                    <input class="form-control" id="smtp-from" name="from_email" type="email" maxlength="254" required dir="ltr" autocomplete="off"
                           autocapitalize="none" spellcheck="false" value="<?= $e($mail['from_email']) ?>">
                </div>
            </div>
            <?= $password('mail') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('AccessAdmin.mail.save')) ?></button>
        </form>
    </section>

    <section class="pms-panel mb-3" aria-labelledby="test-title">
        <h2 class="h5" id="test-title"><?= esc(lang('AccessAdmin.mail.testTitle')) ?></h2>
        <p class="text-body-secondary" id="test-help"><?= esc(lang('AccessAdmin.mail.testHelp')) ?></p>
        <form method="post" action="/admin/mail/test">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="test-to"><?= esc(lang('AccessAdmin.mail.testTo')) ?></label>
                <input class="form-control" id="test-to" name="to" type="email" maxlength="254" required dir="ltr" autocomplete="off"
                       value="<?= $e($testTo) ?>" aria-describedby="test-help">
            </div>
            <button class="btn btn-outline-primary" type="submit"><?= esc(lang('AccessAdmin.mail.testSend')) ?></button>
        </form>
        <h3 class="h6 mt-4"><?= esc(lang('AccessAdmin.mail.flowTitle')) ?></h3>
        <p class="small text-body-secondary mb-0"><?= esc(lang('AccessAdmin.mail.flow')) ?></p>
        <h3 class="h6 mt-3"><?= esc(lang('AccessAdmin.mail.lastFailure')) ?></h3>
        <?php if ($failure === null): ?>
            <p class="small text-body-secondary mb-0"><?= esc(lang('AccessAdmin.mail.noFailure')) ?></p>
        <?php else: ?>
            <p class="small mb-0">
                <span dir="ltr"><?= esc($when($failure['at'])) ?></span>:
                <?= esc(lang('Access.mail.failure.' . $failure['category'])) ?>
            </p>
        <?php endif ?>
    </section>
</div>

<div class="col-lg-5">
    <section class="pms-panel mb-3" aria-labelledby="captcha-title">
        <h2 class="h5" id="captcha-title"><?= esc(lang('AccessAdmin.captcha.title')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('AccessAdmin.captcha.intro')) ?></p>
        <div class="alert alert-<?= $readiness['kind'] === 'lan' && ! $readiness['ok'] ? 'warning' : 'info' ?>" role="note">
            <strong class="d-block"><?= esc(lang('AccessAdmin.captcha.readiness')) ?> <span dir="ltr"><?= esc($host) ?></span></strong>
            <?= esc(lang('AccessAdmin.captcha.kinds.' . $readiness['kind'] . ($readiness['kind'] === 'lan' && ! $readiness['ok'] ? 'Ip' : ''))) ?>
        </div>
        <form method="post" action="/admin/mail/captcha">
            <?= csrf_field() ?>
            <fieldset class="mb-3">
                <legend class="form-label fs-6"><?= esc(lang('AccessAdmin.captcha.version')) ?></legend>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="version" id="captcha-v2" value="v2"<?= $captcha['version'] === 'v2' ? ' checked' : '' ?>>
                    <label class="form-check-label" for="captcha-v2"><?= esc(lang('AccessAdmin.captcha.v2')) ?></label>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="version" id="captcha-v3" value="v3"<?= $captcha['version'] === 'v3' ? ' checked' : '' ?>>
                    <label class="form-check-label" for="captcha-v3"><?= esc(lang('AccessAdmin.captcha.v3')) ?></label>
                </div>
                <div class="form-text"><?= esc(lang('AccessAdmin.captcha.versionHelp')) ?></div>
            </fieldset>
            <div class="mb-3">
                <label class="form-label" for="captcha-site"><?= esc(lang('AccessAdmin.captcha.siteKey')) ?></label>
                <input class="form-control" id="captcha-site" name="site_key" type="text" maxlength="100" dir="ltr" autocomplete="off"
                       autocapitalize="none" spellcheck="false" value="<?= $e($captcha['siteKey']) ?>">
            </div>
            <div class="mb-3">
                <label class="form-label" for="captcha-secret"><?= esc(lang('AccessAdmin.captcha.secret')) ?></label>
                <input class="form-control" id="captcha-secret" name="secret" type="password" maxlength="100" autocomplete="new-password"
                       aria-describedby="captcha-secret-help">
                <div class="form-text" id="captcha-secret-help"><?= esc(lang($captcha['hasSecret'] ? 'AccessAdmin.captcha.secretSaved' : 'AccessAdmin.captcha.secretNone')) ?></div>
            </div>
            <?= $password('captcha') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('AccessAdmin.captcha.save')) ?></button>
            <button class="btn btn-outline-danger" type="submit" name="remove" value="1" formnovalidate><?= esc(lang('AccessAdmin.captcha.remove')) ?></button>
        </form>
        <h3 class="h6 mt-4"><?= esc(lang('AccessAdmin.captcha.flowTitle')) ?></h3>
        <p class="small text-body-secondary"><?= esc(lang('AccessAdmin.captcha.flow')) ?></p>
        <p class="small text-body-secondary mb-0"><?= esc(lang('AccessAdmin.captcha.without')) ?></p>
    </section>

    <section class="pms-panel mb-3" aria-labelledby="server-title">
        <h2 class="h5" id="server-title"><?= esc(lang('AccessAdmin.server.title')) ?></h2>
        <form method="post" action="/admin/mail/server">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="server-name"><?= esc(lang('AccessAdmin.server.name')) ?></label>
                <input class="form-control" id="server-name" name="server_name" type="text" maxlength="60" required dir="auto" autocomplete="off"
                       value="<?= $e($serverName) ?>" aria-describedby="server-name-help">
                <div class="form-text" id="server-name-help"><?= esc(lang('AccessAdmin.server.nameHelp')) ?></div>
            </div>
            <?= $password('server') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('AccessAdmin.server.save')) ?></button>
        </form>
        <dl class="mt-3 mb-0">
            <dt><?= esc(lang('AccessAdmin.server.instanceId')) ?></dt>
            <dd class="text-break mb-1" dir="ltr"><code><?= esc($instanceId) ?></code></dd>
            <dd class="small text-body-secondary mb-0"><?= esc(lang('AccessAdmin.server.instanceHelp')) ?></dd>
        </dl>
    </section>

    <section class="pms-panel" aria-labelledby="recovery-title">
        <h2 class="h5" id="recovery-title"><?= esc(lang('AccessAdmin.recovery.title')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('AccessAdmin.recovery.intro')) ?></p>
        <pre class="pms-code p-2 border rounded text-break" dir="ltr"><code>docker compose exec -u www-data php php spark pms:admin:recovery &lt;username&gt;</code></pre>
        <p class="small text-body-secondary mb-0"><?= esc(lang('AccessAdmin.recovery.after')) ?></p>
    </section>
</div>
</div>
<?= $this->endSection() ?>
