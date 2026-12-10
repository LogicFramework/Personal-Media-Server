<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<h1 class="h3"><?= esc(lang('Admin.settings.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.settings.help')) ?></p>
<div class="row g-3 align-items-start">
<div class="col-lg-7">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.settings.playback')) ?></h2>
        <form method="post" action="/admin/settings">
            <?= csrf_field() ?>
            <?php foreach ($fields as $name => [, $minimum, $maximum]): ?>
                <div class="mb-3">
                    <label class="form-label" for="<?= $name ?>"><?= esc(lang('Admin.settings.fields.' . $name)) ?></label>
                    <input class="form-control" id="<?= $name ?>" name="<?= $name ?>" type="number" inputmode="numeric" required
                           min="<?= $minimum ?>" max="<?= $maximum ?>" aria-describedby="<?= $name ?>-help"
                           value="<?= esc((string) $values[$name], 'attr') ?>">
                    <div class="form-text" id="<?= $name ?>-help"><?= esc(lang('Admin.settings.descriptions.' . $name)) ?></div>
                </div>
            <?php endforeach ?>
            <?= $password('settings') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.settings.save')) ?></button>
        </form>
    </section>
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.settings.transcode.title')) ?></h2>
        <p class="text-body-secondary" id="transcode-help"><?= esc(lang('Admin.settings.transcode.help')) ?></p>
        <div class="alert alert-warning" id="transcode-warning"><?= esc(lang('Admin.settings.transcode.warning')) ?></div>
        <form method="post" action="/admin/settings/transcoding">
            <?= csrf_field() ?>
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="videoTranscodeEnabled" name="videoTranscodeEnabled" value="1"
                       aria-describedby="transcode-help transcode-warning"<?= $transcode['enabled'] ? ' checked' : '' ?>>
                <label class="form-check-label" for="videoTranscodeEnabled"><?= esc(lang('Admin.settings.transcode.enabled')) ?></label>
            </div>
            <div class="mb-3">
                <label class="form-label" for="videoTranscodeMaxHeight"><?= esc(lang('Admin.settings.transcode.maxHeight')) ?></label>
                <select class="form-select" id="videoTranscodeMaxHeight" name="videoTranscodeMaxHeight" aria-describedby="videoTranscodeMaxHeight-help">
                    <?php foreach ($transcode['heights'] as $height): ?>
                        <option value="<?= $height ?>"<?= $height === $transcode['maxHeight'] ? ' selected' : '' ?>><?= $height ?>p</option>
                    <?php endforeach ?>
                </select>
                <div class="form-text" id="videoTranscodeMaxHeight-help"><?= esc(lang('Admin.settings.transcode.maxHeightHelp')) ?></div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="videoEncoder"><?= esc(lang('Admin.settings.transcode.encoder')) ?></label>
                <select class="form-select" id="videoEncoder" name="videoEncoder" aria-describedby="videoEncoder-help">
                    <?php foreach ($transcode['encoders'] as $encoder): ?>
                        <option value="<?= esc($encoder, 'attr') ?>"<?= $encoder === $transcode['encoder'] ? ' selected' : '' ?>><?= esc(lang('Admin.settings.transcode.encoders.' . $encoder)) ?></option>
                    <?php endforeach ?>
                </select>
                <div class="form-text" id="videoEncoder-help"><?= esc(lang('Admin.settings.transcode.encoderHelp')) ?></div>
            </div>
            <?= $password('transcode') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.settings.transcode.save')) ?></button>
        </form>
    </section>
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.settings.cast.title')) ?></h2>
        <p class="text-body-secondary" id="cast-help"><?= esc(lang('Admin.settings.cast.help')) ?></p>
        <?php if ($cast['problem'] !== null): ?>
            <div class="alert alert-warning">
                <?= esc(lang('Admin.settings.cast.problem.' . $cast['problem'])) ?>
                <span class="d-block text-break" dir="ltr"><?= esc($cast['baseUrl']) ?></span>
            </div>
        <?php endif ?>
        <form method="post" action="/admin/settings/cast">
            <?= csrf_field() ?>
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="castEnabled" name="castEnabled" value="1"
                       aria-describedby="cast-help"<?= $cast['enabled'] ? ' checked' : '' ?>>
                <label class="form-check-label" for="castEnabled"><?= esc(lang('Admin.settings.cast.enabled')) ?></label>
            </div>
            <div class="mb-3">
                <label class="form-label" for="castDevice"><?= esc(lang('Admin.settings.cast.device')) ?></label>
                <select class="form-select" id="castDevice" name="castDevice" aria-describedby="castDevice-help">
                    <?php foreach ($cast['devices'] as $device): ?>
                        <option value="<?= esc($device, 'attr') ?>"<?= $device === $cast['device'] ? ' selected' : '' ?>><?= esc(lang('Admin.settings.cast.devices.' . $device)) ?></option>
                    <?php endforeach ?>
                </select>
                <div class="form-text" id="castDevice-help"><?= esc(lang('Admin.settings.cast.deviceHelp')) ?></div>
            </div>
            <?= $password('cast') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.settings.cast.save')) ?></button>
        </form>
    </section>
</div>
<div class="col-lg-5">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Admin.settings.server')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('Admin.settings.serverHelp')) ?></p>
        <dl class="mb-0">
            <dt><?= esc(lang('Admin.settings.mediaRoots')) ?></dt>
            <?php if ($roots === []): ?>
                <dd><?= esc(lang('Admin.settings.notSet')) ?></dd>
            <?php endif ?>
            <?php foreach ($roots as $root): ?>
                <dd class="text-break mb-1" dir="ltr"><?= esc($root) ?></dd>
            <?php endforeach ?>
            <dt class="mt-2"><?= esc(lang('Admin.settings.cachePath')) ?></dt>
            <dd class="text-break mb-0" dir="ltr"><?= esc($cachePath === '' ? lang('Admin.settings.notSet') : $cachePath) ?></dd>
        </dl>
    </section>
    <section class="pms-panel">
        <h2 class="h5"><?= esc(lang('Admin.settings.reset')) ?></h2>
        <p class="text-body-secondary"><?= esc(lang('Admin.settings.resetHelp')) ?></p>
        <form method="post" action="/admin/settings/reset">
            <?= csrf_field() ?>
            <?= $password('reset') ?>
            <button class="btn btn-danger" type="submit"><?= esc(lang('Admin.settings.reset')) ?></button>
        </form>
    </section>
</div>
</div>
<?= $this->endSection() ?>
