<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel">
    <?= view('Modules\Admin\Views\welcome\header', ['number' => $number, 'heading' => lang('Admin.welcome.devices.title'), 'intro' => lang('Admin.welcome.devices.intro')], ['saveData' => false]) ?>

    <p class="fw-semibold"><?= esc(lang('Admin.welcome.devices.modes.' . $mode)) ?></p>

    <?php if ($mode === 'local'): ?>
        <p><?= esc(lang('Admin.welcome.devices.local.how')) ?></p>
        <p class="mb-1 small text-body-secondary"><?= esc(lang('Admin.welcome.devices.local.unix')) ?></p>
        <pre class="bg-body-tertiary p-2 rounded"><code>curl -fsSL https://personal-media.com/install.sh | PMS_LAN=yes bash</code></pre>
        <p class="mb-1 small text-body-secondary"><?= esc(lang('Admin.welcome.devices.local.windows')) ?></p>
        <pre class="bg-body-tertiary p-2 rounded"><code>$env:PMS_LAN='yes'; irm https://personal-media.com/install.ps1 | iex</code></pre>
        <p class="text-body-secondary"><?= esc(lang('Admin.welcome.devices.local.then')) ?></p>
    <?php elseif ($mode === 'own-authority'): ?>
        <p><?= esc(lang('Admin.welcome.devices.own.address')) ?> <strong class="text-break" dir="ltr"><?= esc($serverAddress) ?></strong></p>
        <p><?= esc(lang('Admin.welcome.devices.own.why')) ?></p>
        <?php if ($hasCertificate): ?>
            <p><a class="btn btn-primary" href="/welcome/certificate" download="pms-root-ca.crt"><?= esc(lang('Admin.welcome.devices.own.download')) ?></a></p>
        <?php else: ?>
            <div class="alert alert-warning" role="status"><?= esc(lang('Admin.welcome.devices.own.notYet')) ?></div>
        <?php endif ?>
        <p><?= esc(lang('Admin.welcome.devices.own.send')) ?></p>
        <?php foreach (['windows', 'macos', 'ios', 'android', 'firefox', 'linux'] as $device): ?>
            <details class="mb-2">
                <summary><?= esc(lang('Admin.welcome.devices.own.on.' . $device . '.name')) ?></summary>
                <p class="mt-2 mb-0"><?= esc(lang('Admin.welcome.devices.own.on.' . $device . '.steps')) ?></p>
            </details>
        <?php endforeach ?>
        <div class="alert alert-secondary mt-3" role="note">
            <p class="mb-1"><?= esc(lang('Admin.welcome.devices.own.limitTv')) ?></p>
            <p class="mb-1"><?= esc(lang('Admin.welcome.devices.own.limitCast')) ?></p>
            <p class="mb-0"><?= esc(lang('Admin.welcome.devices.own.limitFixed')) ?></p>
        </div>
    <?php else: ?>
        <p><?= esc(lang('Admin.welcome.devices.public.address')) ?> <strong class="text-break" dir="ltr"><?= esc($serverAddress) ?></strong></p>
        <p class="text-body-secondary"><?= esc(lang('Admin.welcome.devices.public.note')) ?></p>
    <?php endif ?>

    <div class="d-flex flex-wrap gap-2 mt-3">
        <a class="btn btn-quiet" href="<?= esc($back, 'attr') ?>"><?= esc(lang('Admin.welcome.back')) ?></a>
        <form method="post" action="/welcome/skip/devices">
            <?= csrf_field() ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.welcome.continue')) ?></button>
        </form>
    </div>
</div>
<?= $this->endSection() ?>
