<?php
/** Variables: $sources, $typed, $needsPassword, $section, $tab. */
$typed    = is_array($typed ?? null) ? $typed : [];
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
$badge = ['ok' => 'success', 'degraded' => 'warning', 'blocked' => 'danger', 'needs_attention' => 'danger'];
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Sources.web.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Sources.web.help')) ?></p>
<?= view('Modules\Sources\Views\sources\tabs', ['tab' => $tab], ['saveData' => false]) ?>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Sources.web.list')) ?></h2>
    <?php if ($sources === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Sources.web.none')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr>
                    <th scope="col"><?= esc(lang('Sources.web.name')) ?></th>
                    <th scope="col"><?= esc(lang('Sources.web.status')) ?></th>
                    <th scope="col"><?= esc(lang('Sources.web.items')) ?></th>
                    <th scope="col"><?= esc(lang('Sources.web.lastScan')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($sources as $source): ?>
                    <?php $on = $source['enabled'] === true || $source['enabled'] === 't' ?>
                    <tr>
                        <td><a class="text-break" dir="auto" href="/admin/sources/<?= (int) $source['id'] ?>"><?= esc($source['name']) ?></a>
                            <span class="d-block small text-body-secondary text-break" dir="ltr"><?= esc($source['base_url']) ?></span></td>
                        <td>
                            <span class="badge text-bg-<?= $badge[$source['status']] ?? 'secondary' ?>"><?= esc(lang('Sources.status.' . $source['status'])) ?></span>
                            <?php if (! $on): ?><span class="badge text-bg-secondary"><?= esc(lang('Sources.web.off')) ?></span><?php endif ?>
                        </td>
                        <td><?= (int) $source['items'] ?></td>
                        <td><?= $source['last_scan_at'] === null ? esc(lang('Sources.web.never')) : '<time datetime="' . esc((string) $source['last_scan_at'], 'attr') . '">' . esc((string) $source['last_scan_at']) . '</time>' ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>

<section class="pms-panel">
    <h2 class="h5"><?= esc(lang('Sources.web.add')) ?></h2>
    <form method="post" action="/admin/sources">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="name"><?= esc(lang('Sources.web.name')) ?></label>
            <input class="form-control" id="name" name="name" maxlength="80" required value="<?= esc((string) ($typed['name'] ?? ''), 'attr') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="base_url"><?= esc(lang('Sources.web.address')) ?></label>
            <input class="form-control" id="base_url" name="base_url" type="url" maxlength="500" required dir="ltr" aria-describedby="base_url-help" value="<?= esc((string) ($typed['base_url'] ?? ''), 'attr') ?>">
            <div class="form-text" id="base_url-help"><?= esc(lang('Sources.web.addressHelp')) ?></div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="hosts"><?= esc(lang('Sources.web.hosts')) ?></label>
            <textarea class="form-control" id="hosts" name="hosts" rows="2" dir="ltr" aria-describedby="hosts-help"><?= esc((string) ($typed['hosts'] ?? '')) ?></textarea>
            <div class="form-text" id="hosts-help"><?= esc(lang('Sources.web.hostsHelp')) ?></div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="interval"><?= esc(lang('Sources.web.interval')) ?></label>
            <input class="form-control" id="interval" name="interval" type="number" inputmode="numeric" min="60" max="10080" value="<?= esc((string) ($typed['interval'] ?? '720'), 'attr') ?>" aria-describedby="interval-help">
            <div class="form-text" id="interval-help"><?= esc(lang('Sources.web.intervalHelp')) ?></div>
        </div>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="terms" name="terms" value="1" required>
            <label class="form-check-label" for="terms"><?= esc(lang('Sources.web.terms')) ?></label>
        </div>
        <?= $password('create') ?>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.web.addButton')) ?></button>
    </form>
</section>
<?= $this->endSection() ?>
