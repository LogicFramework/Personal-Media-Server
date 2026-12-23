<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?php
$locale       = service('request')->getLocale();
$languageName = static fn (string $code): string => \Locale::getDisplayName($code, $locale) ?: $code;
$sessionKind  = ['browser' => 'Identity.account.kinds.browser', 'app' => 'Identity.account.kinds.app', 'tv' => 'Identity.account.kinds.tv'];
// Every visitor of the public demo shares one account: its email, sessions and devices,
// named by strangers, are not shown.
$demo  = \App\Support\Demo::on();
$email = $demo ? '' : $email;
?>
<div class="pms-wide">
<h1 class="h3 mb-1"><?= esc(lang('Identity.account.title')) ?></h1>
<p class="text-body-secondary text-break" dir="auto">
    <?= esc($email !== '' ? $email : (string) auth()->user()->username) ?>
    · <?= esc(lang($isAdmin ? 'Identity.account.roleAdmin' : 'Identity.account.roleMember')) ?>
</p>

<div class="row g-3 align-items-start">
<div class="col-lg-6">
<section class="pms-panel mb-3" aria-labelledby="identity-title">
    <h2 class="h5" id="identity-title"><?= esc(lang('Identity.identity.title')) ?></h2>
    <form method="post" action="/account/identity">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="display_name"><?= esc(lang('Identity.identity.name')) ?></label>
            <input class="form-control" id="display_name" name="display_name" type="text" maxlength="30" required dir="auto"
                   autocomplete="nickname" value="<?= esc($identity->name, 'attr') ?>">
        </div>
        <fieldset class="mb-3">
            <legend class="form-label fs-6"><?= esc(lang('Identity.identity.avatar')) ?></legend>
            <div class="d-flex flex-wrap gap-2 pms-avatar-choice">
                <?php foreach ($avatars as $avatar): ?>
                    <input class="btn-check" type="radio" name="avatar" id="avatar-<?= esc($avatar, 'attr') ?>" value="<?= esc($avatar, 'attr') ?>"
                           <?= $identity->avatar === $avatar ? 'checked' : '' ?> required>
                    <label class="btn btn-outline-primary" for="avatar-<?= esc($avatar, 'attr') ?>">
                        <img src="/assets/avatars/<?= esc($avatar, 'attr') ?>.svg" alt="<?= esc(lang('Identity.profiles.avatars.' . $avatar), 'attr') ?>">
                    </label>
                <?php endforeach ?>
            </div>
        </fieldset>
        <div class="mb-3">
            <label class="form-label" for="locale"><?= esc(lang('Identity.identity.language')) ?></label>
            <select class="form-select" id="locale" name="locale">
                <?php foreach ($locales as $code): ?>
                    <option value="<?= esc($code, 'attr') ?>" lang="<?= esc($code, 'attr') ?>"<?= $identity->locale === $code ? ' selected' : '' ?>><?= esc(lang('Identity.profiles.locales.' . $code)) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="preferred_audio_lang"><?= esc(lang('Identity.identity.audioLanguage')) ?></label>
            <select class="form-select" id="preferred_audio_lang" name="preferred_audio_lang">
                <option value=""><?= esc(lang('Identity.identity.noAudioLanguage')) ?></option>
                <?php foreach ($languages as $code): ?>
                    <option value="<?= esc($code, 'attr') ?>" lang="<?= esc($code, 'attr') ?>"<?= $identity->preferredAudioLang === $code ? ' selected' : '' ?>><?= esc($languageName($code)) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="preferred_subtitle_lang"><?= esc(lang('Identity.identity.subtitleLanguage')) ?></label>
            <select class="form-select" id="preferred_subtitle_lang" name="preferred_subtitle_lang" aria-describedby="subtitle-language-help">
                <option value=""><?= esc(lang('Identity.identity.noSubtitleLanguage')) ?></option>
                <?php foreach ($languages as $code): ?>
                    <option value="<?= esc($code, 'attr') ?>" lang="<?= esc($code, 'attr') ?>"<?= $identity->preferredSubtitleLang === $code ? ' selected' : '' ?>><?= esc($languageName($code)) ?></option>
                <?php endforeach ?>
            </select>
            <div class="form-text" id="subtitle-language-help"><?= esc(lang('Identity.identity.subtitleLanguageHelp')) ?></div>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-sm-6">
                <label class="form-label" for="subtitle_mode"><?= esc(lang('Identity.identity.subtitleMode')) ?></label>
                <select class="form-select" id="subtitle_mode" name="subtitle_mode">
                    <?php foreach ($subtitleModes as $mode): ?>
                        <option value="<?= esc($mode, 'attr') ?>"<?= $identity->subtitleMode === $mode ? ' selected' : '' ?>><?= esc(lang('Identity.profiles.subtitleModes.' . $mode)) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="col-sm-6">
                <label class="form-label" for="view_mode"><?= esc(lang('Identity.identity.viewMode')) ?></label>
                <select class="form-select" id="view_mode" name="view_mode">
                    <?php foreach ($viewModes as $mode): ?>
                        <option value="<?= esc($mode, 'attr') ?>"<?= $identity->viewMode === $mode ? ' selected' : '' ?>><?= esc(lang('Identity.profiles.viewModes.' . $mode)) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
        </div>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="autoplay_next" name="autoplay_next" value="1"<?= $identity->autoplayNext ? ' checked' : '' ?>>
            <label class="form-check-label" for="autoplay_next"><?= esc(lang('Identity.identity.autoplayNext')) ?></label>
        </div>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Identity.identity.save')) ?></button>
    </form>
</section>

<?php if ($isAdmin): ?>
    <section class="pms-panel mb-3" aria-labelledby="email-title">
        <h2 class="h5" id="email-title"><?= esc(lang('Identity.account.emailTitle')) ?></h2>
        <p class="text-body-secondary" id="email-help"><?= esc(lang('Identity.account.emailHelp')) ?></p>
        <form method="post" action="/account/email">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="account-email"><?= esc(lang('Identity.account.emailLabel')) ?></label>
                <input class="form-control" id="account-email" name="email" type="email" maxlength="254" required dir="ltr" autocomplete="email"
                       value="<?= esc($email, 'attr') ?>" aria-describedby="email-help">
            </div>
            <div class="mb-3">
                <label class="form-label" for="email_current_password"><?= esc(lang('Identity.account.currentPassword')) ?></label>
                <input class="form-control" id="email_current_password" name="current_password" type="password" maxlength="255" required autocomplete="current-password">
            </div>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Identity.account.emailSave')) ?></button>
        </form>
    </section>
    <section class="pms-panel mb-3" aria-labelledby="password-title">
        <h2 class="h5" id="password-title"><?= esc(lang('Identity.account.changePassword')) ?></h2>
        <p class="text-body-secondary" id="password-help"><?= esc(lang('Identity.account.passwordHelp')) ?></p>
        <form method="post" action="/account/password">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="current_password"><?= esc(lang('Identity.account.currentPassword')) ?></label>
                <input class="form-control" id="current_password" name="current_password" type="password" maxlength="255" required autocomplete="current-password">
            </div>
            <div class="mb-3">
                <label class="form-label" for="new_password"><?= esc(lang('Identity.account.newPassword')) ?></label>
                <input class="form-control" id="new_password" name="new_password" type="password" minlength="10" maxlength="255" required
                       autocomplete="new-password" aria-describedby="password-help">
            </div>
            <div class="mb-3">
                <label class="form-label" for="new_password_again"><?= esc(lang('Identity.account.newPasswordAgain')) ?></label>
                <input class="form-control" id="new_password_again" name="new_password_again" type="password" minlength="10" maxlength="255" required autocomplete="new-password">
            </div>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Identity.account.changePassword')) ?></button>
        </form>
    </section>
<?php endif ?>
<?php if ($mayUseTwoFactor || $twoFactor['enabled']): ?>
    <section class="pms-panel mb-3" aria-labelledby="two-factor-title">
        <h2 class="h5" id="two-factor-title"><?= esc(lang('Identity.twoFactor.title')) ?>
            <span class="pms-tag"><?= esc(lang($twoFactor['enabled'] ? 'Identity.twoFactor.on' : 'Identity.twoFactor.off')) ?></span></h2>
        <?php if (! $twoFactor['enabled']): ?>
            <p class="text-body-secondary"><?= esc(lang('Identity.twoFactor.offHelp')) ?></p>
            <form method="post" action="/account/two-factor/setup">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit"><?= esc(lang('Identity.twoFactor.setUp')) ?></button>
            </form>
        <?php else: ?>
            <p class="text-body-secondary"><?= esc(lang('Identity.twoFactor.onHelp')) ?></p>
            <p><?= esc(lang('Identity.twoFactor.recoveryLeft', [$twoFactor['recovery_left']])) ?></p>
            <form method="post" action="/account/two-factor/recovery-codes" class="mb-3">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="recovery-password"><?= esc(lang('Identity.account.currentPassword')) ?></label>
                    <input class="form-control" id="recovery-password" name="password" type="password" maxlength="255" required autocomplete="current-password">
                </div>
                <button class="btn btn-outline-primary" type="submit"><?= esc(lang('Identity.twoFactor.newCodes')) ?></button>
            </form>
            <details>
                <summary class="text-danger"><?= esc(lang('Identity.twoFactor.turnOff')) ?></summary>
                <form method="post" action="/account/two-factor/disable" class="mt-3">
                    <?= csrf_field() ?>
                    <p><?= esc(lang('Identity.twoFactor.turnOffWarning')) ?></p>
                    <div class="mb-3">
                        <label class="form-label" for="disable-two-factor-password"><?= esc(lang('Identity.account.currentPassword')) ?></label>
                        <input class="form-control" id="disable-two-factor-password" name="password" type="password" maxlength="255" required autocomplete="current-password">
                    </div>
                    <button class="btn btn-danger" type="submit"><?= esc(lang('Identity.twoFactor.turnOff')) ?></button>
                </form>
            </details>
        <?php endif ?>
    </section>
<?php endif ?>
<?php if (! $isAdmin): ?>
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Identity.account.noPasswordTitle')) ?></h2>
        <p class="mb-0 text-body-secondary"><?= esc(lang('Identity.account.noPasswordHelp')) ?></p>
    </section>
<?php endif ?>
</div>

<div class="col-lg-6">
<section class="pms-panel mb-3" aria-labelledby="sessions-title">
    <h2 class="h5" id="sessions-title"><?= esc(lang('Identity.account.sessions')) ?></h2>
    <p class="text-body-secondary"><?= esc(lang('Identity.account.sessionsHelp')) ?></p>
    <?php if ($demo): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('App.demo.notShown')) ?></p>
    <?php elseif ($sessions === []): ?>
        <p class="text-body-secondary"><?= esc(lang('Identity.account.noSessions')) ?></p>
    <?php else: ?>
        <ul class="list-group list-group-flush mb-3">
            <?php foreach ($sessions as $s): ?>
                <li class="list-group-item px-0 d-flex flex-wrap justify-content-between gap-2">
                    <div>
                        <strong class="d-block text-break" dir="auto"><?= esc((string) $s['name']) ?></strong>
                        <span class="d-block small text-body-secondary">
                            <?= esc(lang($sessionKind[$s['kind']] ?? 'Identity.account.kinds.app')) ?>
                            <?php if ($s['current']): ?> · <span class="badge text-bg-primary"><?= esc(lang('Identity.account.thisDevice')) ?></span><?php endif ?>
                        </span>
                        <?php if ($s['last_used_at'] !== null): ?>
                            <span class="d-block small text-body-secondary" dir="ltr"><?= esc(lang('Identity.devices.lastUsed')) ?> <?= esc(str_replace('T', ' ', substr((string) $s['last_used_at'], 0, 16)) . ' UTC') ?></span>
                        <?php endif ?>
                    </div>
                    <?php if (! $s['current']): ?>
                        <form method="post" action="/account/sessions/<?= esc((string) $s['id'], 'attr') ?>/revoke">
                            <?= csrf_field() ?>
                            <button class="btn btn-sm btn-outline-danger" type="submit"
                                    aria-label="<?= esc(lang('Identity.account.revoke') . ': ' . $s['name'], 'attr') ?>"><?= esc(lang('Identity.account.revoke')) ?></button>
                        </form>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
        <form method="post" action="/account/sessions/revoke-others">
            <?= csrf_field() ?>
            <button class="btn btn-outline-danger" type="submit"><?= esc(lang('Identity.account.signOutOthers')) ?></button>
        </form>
    <?php endif ?>
</section>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Identity.devices.title')) ?></h2>
    <p><a href="/pair"><?= esc(lang('Identity.devices.connect')) ?></a></p>
    <?php if ($demo): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('App.demo.notShown')) ?></p>
    <?php else: ?>
        <?= view('Modules\Identity\Views\devices', [
            'devices'  => $devices,
            'base'     => '/account',
            'password' => static fn (int $id): string => '',
        ], ['saveData' => false]) ?>
    <?php endif ?>
</section>

<section class="pms-panel">
    <h2 class="h5"><?= esc(lang('Identity.account.serversTitle')) ?></h2>
    <p class="text-body-secondary"><?= esc(lang('Identity.account.serversHelp')) ?></p>
    <a class="btn btn-outline-primary" href="/servers"><?= esc(lang('Identity.menu.servers')) ?></a>
</section>
</div>
</div>
</div>
<?= $this->endSection() ?>
