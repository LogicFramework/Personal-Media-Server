<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-wide pms-servers">
    <h1 class="h3 mb-1"><?= esc(lang('AccessAdmin.servers.title')) ?></h1>
    <p class="text-body-secondary"><?= esc(lang('AccessAdmin.servers.intro')) ?></p>

    <div class="row g-3 align-items-start">
        <div class="col-lg-7">
            <section class="pms-panel mb-3" aria-labelledby="servers-list-title"
                     data-servers data-server-name="<?= esc($serverName, 'attr') ?>"
                     data-strings="<?= esc(json_encode($strings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'attr') ?>">
                <h2 class="h5" id="servers-list-title"><?= esc(lang('AccessAdmin.servers.listTitle')) ?></h2>
                <p class="text-body-secondary mb-2" data-servers-nojs><?= esc(lang('AccessAdmin.servers.needsScript')) ?></p>
                <p class="visually-hidden" role="status" aria-live="polite" data-servers-status></p>
                <ul class="list-group list-group-flush mb-3" data-servers-list></ul>

                <form data-servers-add novalidate hidden>
                    <h3 class="h6"><?= esc(lang('AccessAdmin.servers.addTitle')) ?></h3>
                    <?php // The list lives in the browser, out of reach of DemoGuard, so the demo turns the form off here. ?>
                    <?php $demo = \App\Support\Demo::on(); ?>
                    <?php if ($demo): ?>
                        <p class="small text-warning-emphasis"><?= esc(lang('App.demo.refused')) ?></p>
                    <?php endif ?>
                    <fieldset<?= $demo ? ' disabled' : '' ?>>
                    <div class="mb-3">
                        <label class="form-label" for="server-name"><?= esc(lang('AccessAdmin.servers.name')) ?></label>
                        <input class="form-control" id="server-name" name="name" type="text" maxlength="60" autocomplete="off" dir="auto" required
                               aria-describedby="server-name-help">
                        <div class="form-text" id="server-name-help"><?= esc(lang('AccessAdmin.servers.nameHelp')) ?></div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="server-url"><?= esc(lang('AccessAdmin.servers.url')) ?></label>
                        <input class="form-control" id="server-url" name="url" type="url" inputmode="url" maxlength="255" autocomplete="off"
                               autocapitalize="none" spellcheck="false" dir="ltr" required placeholder="https://media.example.com"
                               aria-describedby="server-url-help server-url-error">
                        <div class="form-text" id="server-url-help"><?= esc(lang('AccessAdmin.servers.urlHelp')) ?></div>
                        <div class="invalid-feedback d-block" id="server-url-error" data-servers-error role="alert"></div>
                    </div>
                    <button class="btn btn-primary" type="submit"><?= esc(lang('AccessAdmin.servers.add')) ?></button>
                    </fieldset>
                </form>
            </section>
        </div>
        <div class="col-lg-5">
            <section class="pms-panel mb-3">
                <h2 class="h5"><?= esc(lang('AccessAdmin.servers.howTitle')) ?></h2>
                <ul class="ps-3 mb-0">
                    <?php foreach (['independent', 'storage', 'nothingShared', 'stored', 'signOut'] as $point): ?>
                        <li class="mb-2"><?= esc(lang('AccessAdmin.servers.how.' . $point)) ?></li>
                    <?php endforeach ?>
                </ul>
            </section>
            <section class="pms-panel mb-3">
                <h2 class="h5"><?= esc(lang('AccessAdmin.servers.remoteTitle')) ?></h2>
                <ul class="ps-3 mb-0">
                    <?php foreach (['domain', 'vpn', 'verify', 'ports'] as $point): ?>
                        <li class="mb-2"><?= esc(lang('AccessAdmin.servers.remote.' . $point)) ?></li>
                    <?php endforeach ?>
                </ul>
            </section>
            <section class="pms-panel">
                <h2 class="h5"><?= esc(lang('AccessAdmin.servers.returnTitle')) ?></h2>
                <p class="mb-0"><?= esc(lang('AccessAdmin.servers.returnBody')) ?></p>
            </section>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
