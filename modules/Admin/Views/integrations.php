<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
?>
<h1 class="h3"><?= esc(lang('Admin.integrations.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.integrations.help')) ?></p>
<?php if ($message !== null): ?>
    <div class="alert alert-info" role="status"><?= esc($message) ?></div>
<?php endif ?>
<section class="pms-panel mb-3" aria-labelledby="scan-key-title">
    <h2 class="h5" id="scan-key-title"><?= esc(lang('Admin.integrations.key.title')) ?></h2>
    <p class="text-body-secondary"><?= esc(lang('Admin.integrations.key.help')) ?></p>
    <dl class="row mb-3">
        <dt class="col-sm-4"><?= esc(lang('Admin.integrations.key.address')) ?></dt>
        <dd class="col-sm-8 text-break" dir="ltr"><code>POST <?= esc($scanUrl) ?></code></dd>
        <dt class="col-sm-4"><?= esc(lang('Admin.integrations.key.state')) ?></dt>
        <dd class="col-sm-8">
            <?= esc($keyCreatedAt === null ? lang('Admin.integrations.key.none') : lang('Admin.integrations.key.since', [$keyCreatedAt . ' UTC'])) ?>
        </dd>
    </dl>
    <?php if ($newKey !== null): ?>
        <div class="alert alert-success" role="status">
            <label class="form-label fw-semibold" for="integration-key"><?= esc(lang('Admin.integrations.key.new')) ?></label>
            <input class="form-control font-monospace mb-2" id="integration-key" type="text" readonly dir="ltr" autocomplete="off" spellcheck="false"
                   value="<?= esc($newKey, 'attr') ?>" aria-describedby="integration-key-help">
            <p class="form-text mb-0" id="integration-key-help"><?= esc(lang('Admin.integrations.key.once')) ?></p>
        </div>
    <?php endif ?>
    <p class="small text-body-secondary"><?= esc(lang('Admin.integrations.key.how')) ?></p>
    <div class="d-flex flex-wrap gap-3 align-items-start">
        <form method="post" action="/admin/integrations/key">
            <?= csrf_field() ?>
            <?= $password('key-create') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang($keyCreatedAt === null ? 'Admin.integrations.key.create' : 'Admin.integrations.key.replace')) ?></button>
        </form>
        <?php if ($keyCreatedAt !== null): ?>
            <form method="post" action="/admin/integrations/key/revoke">
                <?= csrf_field() ?>
                <?= $password('key-revoke') ?>
                <button class="btn btn-outline-danger" type="submit"><?= esc(lang('Admin.integrations.key.revoke')) ?></button>
            </form>
        <?php endif ?>
    </div>
</section>
<section class="pms-panel mb-3" aria-labelledby="targets-title">
    <h2 class="h5" id="targets-title"><?= esc(lang('Admin.integrations.targets.title')) ?></h2>
    <p class="text-body-secondary"><?= esc(lang('Admin.integrations.targets.help')) ?></p>
    <?php if ($targets === []): ?>
        <p><?= esc(lang('Admin.integrations.targets.none')) ?></p>
    <?php else: ?>
        <ul class="list-group list-group-flush mb-3">
            <?php foreach ($targets as $target): ?>
                <li class="list-group-item px-0">
                    <div class="d-flex flex-wrap gap-2 align-items-baseline">
                        <strong class="me-auto"><?= esc(lang('Admin.integrations.targets.kinds.' . $target['kind'])) ?> · <span dir="ltr"><?= esc($target['host']) ?></span></strong>
                        <?php if ($target['last_status'] !== null): ?>
                            <span class="badge <?= $target['last_status'] === 'sent' ? 'text-bg-success' : 'text-bg-danger' ?>">
                                <?= esc(lang('Admin.integrations.targets.status.' . $target['last_status'])) ?>
                            </span>
                        <?php endif ?>
                    </div>
                    <p class="small text-body-secondary mb-2">
                        <?= esc(implode(', ', array_map(static fn (string $event): string => lang('Admin.integrations.targets.events.' . $event), $target['events']))) ?>
                        <?php if ($target['last_at'] !== null): ?>
                            · <?= esc(lang('Admin.integrations.targets.last', [$target['last_at'] . ' UTC'])) ?><?= $target['last_error'] === null ? '' : ' (' . esc($target['last_error']) . ')' ?>
                        <?php endif ?>
                    </p>
                    <div class="d-flex flex-wrap gap-2 align-items-start">
                        <form method="post" action="/admin/integrations/targets/<?= (int) $target['id'] ?>/test">
                            <?= csrf_field() ?>
                            <button class="btn btn-outline-secondary btn-sm" type="submit"><?= esc(lang('Admin.integrations.targets.test')) ?></button>
                        </form>
                        <details>
                            <summary class="btn btn-outline-danger btn-sm"><?= esc(lang('Admin.integrations.targets.remove')) ?></summary>
                            <form method="post" action="/admin/integrations/targets/<?= (int) $target['id'] ?>/delete" class="mt-2">
                                <?= csrf_field() ?>
                                <?= $password('target-remove-' . (int) $target['id']) ?>
                                <button class="btn btn-danger btn-sm" type="submit"><?= esc(lang('Admin.integrations.targets.removeConfirm')) ?></button>
                            </form>
                        </details>
                    </div>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
    <?php if (count($targets) < \Modules\Admin\Services\NotificationTargets::MAX): ?>
        <h3 class="h6"><?= esc(lang('Admin.integrations.targets.add')) ?></h3>
        <form method="post" action="/admin/integrations/targets" autocomplete="off">
            <?= csrf_field() ?>
            <fieldset class="mb-3">
                <legend class="form-label fs-6"><?= esc(lang('Admin.integrations.targets.kind')) ?></legend>
                <?php foreach (\Modules\Admin\Services\NotificationTargets::KINDS as $kind): ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="kind" id="target-kind-<?= $kind ?>" value="<?= $kind ?>" required
                               <?= ($old['kind'] ?? 'ntfy') === $kind ? 'checked' : '' ?>>
                        <label class="form-check-label" for="target-kind-<?= $kind ?>"><?= esc(lang('Admin.integrations.targets.kinds.' . $kind)) ?></label>
                    </div>
                <?php endforeach ?>
            </fieldset>
            <div class="mb-3">
                <label class="form-label" for="target-url"><?= esc(lang('Admin.integrations.targets.url')) ?></label>
                <input class="form-control" id="target-url" name="url" type="url" required maxlength="500" dir="ltr" spellcheck="false"
                       placeholder="https://ntfy.sh" value="<?= esc((string) ($old['url'] ?? ''), 'attr') ?>" aria-describedby="target-url-help">
                <div class="form-text" id="target-url-help"><?= esc(lang('Admin.integrations.targets.urlHelp')) ?></div>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label" for="target-topic"><?= esc(lang('Admin.integrations.targets.topic')) ?></label>
                    <input class="form-control" id="target-topic" name="topic" type="text" maxlength="64" pattern="[A-Za-z0-9_\-]{1,64}" dir="ltr" spellcheck="false"
                           aria-describedby="target-topic-help">
                    <div class="form-text" id="target-topic-help"><?= esc(lang('Admin.integrations.targets.topicHelp')) ?></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="target-token"><?= esc(lang('Admin.integrations.targets.token')) ?></label>
                    <input class="form-control" id="target-token" name="token" type="password" maxlength="200" autocomplete="off" aria-describedby="target-token-help">
                    <div class="form-text" id="target-token-help"><?= esc(lang('Admin.integrations.targets.tokenHelp')) ?></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="target-secret"><?= esc(lang('Admin.integrations.targets.secret')) ?></label>
                    <input class="form-control" id="target-secret" name="secret" type="password" maxlength="200" autocomplete="off" aria-describedby="target-secret-help">
                    <div class="form-text" id="target-secret-help"><?= esc(lang('Admin.integrations.targets.secretHelp')) ?></div>
                </div>
            </div>
            <fieldset class="mb-3">
                <legend class="form-label fs-6"><?= esc(lang('Admin.integrations.targets.which')) ?></legend>
                <?php foreach (\Modules\Admin\Services\NotificationTargets::EVENTS as $event): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="events[]" id="target-event-<?= $event ?>" value="<?= $event ?>"
                               <?= in_array($event, $old['events'] ?? ['titles'], true) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="target-event-<?= $event ?>"><?= esc(lang('Admin.integrations.targets.events.' . $event)) ?></label>
                    </div>
                <?php endforeach ?>
            </fieldset>
            <p class="small text-body-secondary"><?= esc(lang('Admin.integrations.targets.privacy')) ?></p>
            <?= $password('target-add') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.integrations.targets.save')) ?></button>
        </form>
    <?php else: ?>
        <p class="mb-0"><?= esc(lang('Admin.integrations.targets.errMany', [\Modules\Admin\Services\NotificationTargets::MAX])) ?></p>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
