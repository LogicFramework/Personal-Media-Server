<?php
/** @var array{site_key: string}|null $captcha */
if ($captcha === null) {
    return;
}
?>
<div class="mb-3">
    <div class="g-recaptcha" data-sitekey="<?= esc($captcha['site_key'], 'attr') ?>"></div>
    <noscript><p class="small text-body-secondary mb-0"><?= esc(lang('Access.login.captchaNeedsScript')) ?></p></noscript>
</div>
<script src="https://www.google.com/recaptcha/api.js" async defer></script>
