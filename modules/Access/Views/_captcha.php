<?php
/** @var array{provider: string, site_key: string}|null $captcha */
if ($captcha === null) {
    return;
}

$key = esc($captcha['site_key'], 'attr');
?>
<?php if ($captcha['provider'] === 'recaptcha_v3'): ?>
    <?php // v3 shows nothing: the script scores the visit when the form is sent. ?>
    <div data-recaptcha-v3 data-sitekey="<?= $key ?>" data-action="login"></div>
    <p class="small text-body-secondary mb-3"><?= esc(lang('Access.login.captchaInvisible')) ?></p>
    <noscript><p class="small text-body-secondary mb-0"><?= esc(lang('Access.login.captchaNeedsScript')) ?></p></noscript>
    <script src="https://www.google.com/recaptcha/api.js?render=<?= esc(rawurlencode($captcha['site_key']), 'url') ?>" async defer></script>
    <script src="/assets/js/recaptcha-v3.js" defer></script>
<?php else: ?>
    <div class="mb-3">
        <div class="g-recaptcha" data-sitekey="<?= $key ?>"></div>
        <noscript><p class="small text-body-secondary mb-0"><?= esc(lang('Access.login.captchaNeedsScript')) ?></p></noscript>
    </div>
    <script src="https://www.google.com/recaptcha/api.js" async defer></script>
<?php endif ?>
