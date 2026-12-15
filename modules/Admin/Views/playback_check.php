<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.playbackCheck.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.playbackCheck.help')) ?></p>
<?php if (! $worker): ?>
    <p class="alert alert-danger" role="alert"><?= esc(lang('Admin.health.noWorker')) ?></p>
<?php endif ?>
<?php if ($requested): ?>
    <p class="alert alert-info" role="status"><?= esc(lang('Admin.playbackCheck.waiting')) ?></p>
<?php endif ?>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.playbackCheck.file')) ?></h2>
    <p class="text-break mb-1" dir="auto"><?= esc($diagnosis['file']['path']) ?></p>
    <p class="small text-body-secondary mb-3">
        <?= esc(lang('Admin.playbackCheck.container', [$diagnosis['file']['container'] ?? '-'])) ?>
        · <?= esc(lang('Admin.playbackCheck.status', [lang('Library.web.statuses.' . $diagnosis['file']['status'])])) ?>
        <?php if (! $diagnosis['file']['probed']): ?>· <?= esc(lang('Admin.playbackCheck.notRead')) ?><?php endif ?>
    </p>
    <ul class="list-group list-group-flush">
        <?php foreach ($diagnosis['streams'] as $stream): ?>
            <li class="list-group-item px-0 small" dir="ltr">
                <?= esc(lang('Admin.playbackCheck.kinds.' . $stream['kind'])) ?> #<?= (int) $stream['index'] ?>:
                <?= esc(trim($stream['codec'] . ' ' . $stream['profile'])) ?>
                <?php if ($stream['kind'] === 'video'): ?>
                    <?= $stream['level'] !== null ? esc(lang('Admin.playbackCheck.level', [(string) $stream['level']])) : '' ?>
                    <?= $stream['width'] !== null ? esc((int) $stream['width'] . '×' . (int) $stream['height']) : '' ?>
                <?php else: ?>
                    <?= $stream['channels'] !== null ? esc(lang('Admin.playbackCheck.channels', [(string) $stream['channels']])) : '' ?>
                    <?= esc($stream['language']) ?>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
</section>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Admin.playbackCheck.decisions')) ?></h2>
    <?php if ($diagnosis['decisions'] === []): ?>
        <p class="mb-0"><?= esc(lang('Admin.playbackCheck.noDecisions')) ?></p>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($diagnosis['decisions'] as $device => $decision): ?>
                <li class="list-group-item px-0">
                    <strong class="d-block"><?= esc(lang('Admin.playbackCheck.devices.' . $device)) ?></strong>
                    <span><?= esc(lang('Playback.player.modes.' . $decision['mode'])) ?></span>
                    <?php foreach ($decision['reasons'] as $reason): ?>
                        <code class="d-block small" dir="ltr"><?= esc($reason) ?></code>
                    <?php endforeach ?>
                </li>
            <?php endforeach ?>
        </ul>
        <p class="small text-body-secondary mt-2 mb-0"><?= esc(lang('Admin.playbackCheck.decisionsNote')) ?></p>
    <?php endif ?>
</section>

<section class="pms-panel">
    <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
        <h2 class="h5 mb-0 me-auto"><?= esc(lang('Admin.playbackCheck.trial')) ?></h2>
        <form method="post" action="/admin/playback-check/<?= (int) $diagnosis['file']['id'] ?>">
            <?= csrf_field() ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.playbackCheck.run')) ?></button>
        </form>
    </div>
    <?php if ($last === null): ?>
        <p class="mb-0"><?= esc(lang('Admin.playbackCheck.never')) ?></p>
    <?php else: ?>
        <p class="mb-1">
            <span class="pms-tag <?= $last['ok'] ? '' : 'pms-tag-warning' ?>"><?= esc(lang($last['ok'] ? 'Admin.health.statuses.ok' : 'Admin.health.statuses.failed')) ?></span>
            <?= esc(lang('Playback.probe.reason.' . $last['reason'])) ?>
            <span class="small text-body-secondary" dir="ltr">(<?= esc(gmdate('Y-m-d H:i', (int) $last['at']) . ' UTC, ' . $last['seconds'] . ' s') ?>)</span>
        </p>
        <?php if ($last['detail'] !== ''): ?>
            <pre class="small text-break" dir="ltr"><?= esc($last['detail']) ?></pre>
        <?php endif ?>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
