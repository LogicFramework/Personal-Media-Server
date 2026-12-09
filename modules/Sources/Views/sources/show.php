<?php
/**
 * One source. Variables: $source, $feeds, $pages, $hosts, $runs, $versions, $providers, $terms,
 * $tasks, $items, $bases, $downloads, $needsPassword, $section.
 */
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
$flag  = static fn (mixed $v): bool => $v === true || $v === 't' || $v === '1' || $v === 1;
$id    = (int) $source['id'];
$base  = '/admin/sources/' . $id;
$badge = ['ok' => 'success', 'degraded' => 'warning', 'blocked' => 'danger', 'needs_attention' => 'danger'];
$post  = static fn (string $to, string $label, string $class = 'btn-outline-secondary btn-sm', string $extra = ''): string => '<form method="post" action="' . esc($to, 'attr') . '" class="d-inline">' . csrf_field() . $extra
    . '<button class="btn ' . $class . '" type="submit">' . esc($label) . '</button></form>';
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<a class="pms-back" href="/admin/sources"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Sources.web.title')) ?></a>
<h1 class="h3 text-break" dir="auto"><?= esc($source['name']) ?></h1>
<p>
    <span class="badge text-bg-<?= $badge[$source['status']] ?? 'secondary' ?>"><?= esc(lang('Sources.status.' . $source['status'])) ?></span>
    <?php if (! $flag($source['enabled'])): ?><span class="badge text-bg-secondary"><?= esc(lang('Sources.web.off')) ?></span><?php endif ?>
    <span class="small text-body-secondary text-break" dir="ltr"><?= esc($source['base_url']) ?></span>
</p>

<?php if (in_array($source['status'], ['blocked', 'needs_attention'], true)): ?>
    <section class="pms-panel mb-3 border-danger">
        <h2 class="h5"><?= esc(lang('Sources.web.attention.' . $source['status'])) ?></h2>
        <p><?= esc(lang('Sources.web.attention.help')) ?></p>
        <form method="post" action="<?= $base ?>/resume">
            <?= csrf_field() ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.web.resume')) ?></button>
        </form>
    </section>
<?php endif ?>

<div class="row g-3 align-items-start">
<div class="col-lg-7">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Sources.web.showPage')) ?></h2>
        <?php if ($showPages === []): ?>
            <p class="small text-body-secondary"><?= esc(lang('Sources.web.showsHelp')) ?></p>
        <?php endif ?>
        <?php foreach ($showPages as $pageUrl): ?>
            <form method="post" action="<?= $base ?>/shows/update" class="mb-2">
                <?= csrf_field() ?>
                <input type="hidden" name="old" value="<?= esc($pageUrl, 'attr') ?>">
                <label class="form-label small text-body-secondary" for="page_<?= md5($pageUrl) ?>"><?= esc(lang('Sources.web.showUrl')) ?></label>
                <div class="input-group">
                    <input class="form-control" id="page_<?= md5($pageUrl) ?>" name="url" type="url" maxlength="500" required dir="ltr" value="<?= esc($pageUrl, 'attr') ?>">
                    <button class="btn btn-outline-primary" type="submit"><?= esc(lang('Sources.web.showSave')) ?></button>
                    <?php if (count($showPages) > 1): ?>
                        <button class="btn btn-outline-secondary" type="submit" formaction="<?= $base ?>/shows/remove" formnovalidate><?= esc(lang('Sources.web.showRemove')) ?></button>
                    <?php endif ?>
                </div>
            </form>
        <?php endforeach ?>
        <details class="mb-3" <?= $showPages === [] ? 'open' : '' ?>>
            <?php if ($showPages !== []): ?>
                <summary class="small"><?= esc(lang('Sources.web.showAddAnother')) ?></summary>
            <?php endif ?>
            <form method="post" action="<?= $base ?>/shows" class="mt-2">
                <?= csrf_field() ?>
                <div class="input-group">
                    <input class="form-control" name="url" type="url" maxlength="500" required dir="ltr" placeholder="<?= esc($source['base_url'], 'attr') ?>" aria-label="<?= esc(lang('Sources.web.showUrl'), 'attr') ?>">
                    <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.web.showAdd')) ?></button>
                </div>
            </form>
        </details>
        <?php if ($shows !== []): ?>
            <h3 class="h6 mt-3"><?= esc(lang('Sources.web.showsFound')) ?></h3>
            <ul class="list-group list-group-flush">
                <?php foreach ($shows as $show): ?>
                    <li class="list-group-item bg-transparent px-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span dir="auto"><strong><?= esc($show['name']) ?></strong>
                            <span class="small text-body-secondary"><?= esc(lang('Sources.web.showEpisodes', [$show['episodes']])) ?></span></span>
                        <form method="post" action="<?= isset($following[mb_strtolower($show['name'])]) ? '/following/' . $following[mb_strtolower($show['name'])] . '/unfollow' : '/following' ?>" class="d-inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="name" value="<?= esc($show['name'], 'attr') ?>">
                            <input type="hidden" name="return" value="<?= $base ?>">
                            <?php if (isset($following[mb_strtolower($show['name'])])): ?>
                                <button class="btn btn-sm btn-outline-secondary" type="submit"><?= esc(lang('Sources.following.unfollow')) ?></button>
                            <?php else: ?>
                                <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Sources.web.follow')) ?></button>
                            <?php endif ?>
                        </form>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>

    <?php if (count($providers) > 1): ?>
        <section class="pms-panel mb-3">
            <h2 class="h5"><?= esc(lang('Sources.web.aiTitle')) ?></h2>
            <form method="post" action="<?= $base ?>/ai" class="d-flex flex-wrap gap-2 align-items-center">
                <?= csrf_field() ?>
                <select class="form-select w-auto" name="ai_provider_id" aria-label="<?= esc(lang('Sources.web.aiProvider'), 'attr') ?>">
                    <option value=""><?= esc(lang('Sources.web.noProvider')) ?></option>
                    <?php foreach ($providers as $provider): ?>
                        <option value="<?= (int) $provider['id'] ?>" <?= (int) $source['ai_provider_id'] === (int) $provider['id'] ? 'selected' : '' ?>><?= esc($provider['label'] . ' · ' . $provider['model']) ?></option>
                    <?php endforeach ?>
                </select>
                <button class="btn btn-primary btn-sm" type="submit"><?= esc(lang('Sources.web.save')) ?></button>
            </form>
        </section>
    <?php endif ?>

    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Sources.web.rules')) ?></h2>
        <?php if ($versions === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Sources.web.noRules')) ?></p>
        <?php endif ?>
        <?php foreach ($versions as $type => $list): ?>
            <h3 class="h6 mt-2"><?= esc(lang('Sources.pageTypes.' . $type)) ?></h3>
            <?php if ($list === []): ?>
                <p class="text-body-secondary small"><?= esc(lang('Sources.web.noVersions')) ?></p>
            <?php endif ?>
            <ul class="list-group list-group-flush mb-2">
                <?php foreach ($list as $set): ?>
                    <?php $report = json_decode((string) $set['validation_report'], true) ?: [] ?>
                    <li class="list-group-item bg-transparent px-0">
                        <span class="d-flex flex-wrap align-items-center gap-2">
                            <strong><?= esc(lang('Sources.web.version', [(int) $set['version']])) ?></strong>
                            <span class="badge text-bg-<?= $set['status'] === 'active' ? 'success' : ($set['status'] === 'candidate' ? 'info' : ($set['status'] === 'degraded' ? 'warning' : 'secondary')) ?>"><?= esc(lang('Sources.ruleStatus.' . $set['status'])) ?></span>
                            <span class="small text-body-secondary"><?= esc(lang('Sources.origin.' . $set['origin'])) ?></span>
                        </span>
                        <?php if (isset($report['checks'])): ?>
                            <ul class="small mb-1">
                                <?php foreach ($report['checks'] as $check): ?>
                                    <li><?= $check['passed'] ? '✓' : '✗' ?> <?= esc($check['detail']) ?></li>
                                <?php endforeach ?>
                            </ul>
                            <?php if (! empty($report['preview'])): ?>
                                <details class="small mb-1"><summary><?= esc(lang('Sources.web.preview')) ?></summary>
                                    <ul class="mb-0">
                                        <?php foreach ($report['preview'] as $row): ?>
                                            <li dir="auto"><?= esc(trim($row['name'] . ' ' . ($row['season'] !== null ? sprintf('S%02dE%02d', (int) $row['season'], (int) $row['episode']) : ''))) ?></li>
                                        <?php endforeach ?>
                                    </ul></details>
                            <?php endif ?>
                        <?php endif ?>
                        <?php if (in_array($set['status'], ['candidate', 'retired'], true)): ?>
                            <form method="post" action="<?= $base ?>/rules/<?= (int) $set['id'] ?>/activate" class="d-inline"><?= csrf_field() ?>
                                <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Sources.web.activate')) ?></button>
                            </form>
                            <?php if ($set['status'] === 'candidate'): ?>
                                <?= $post($base . '/rules/' . (int) $set['id'] . '/reject', lang('Sources.web.reject')) ?>
                            <?php endif ?>
                        <?php endif ?>
                    </li>
                <?php endforeach ?>
            </ul>
            <?php if (count(array_filter($list, static fn (array $s): bool => $s['status'] === 'retired')) > 0): ?>
                <?= $post($base . '/rules/rollback', lang('Sources.web.rollback'), 'btn-outline-secondary btn-sm', '<input type="hidden" name="page_type" value="' . esc((string) $type, 'attr') . '">') ?>
            <?php endif ?>
        <?php endforeach ?>
    </section>

    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Sources.web.runs')) ?></h2>
        <?php if ($runs === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Sources.web.noRuns')) ?></p>
        <?php else: ?>
            <ul class="list-unstyled small mb-0">
                <?php foreach ($runs as $run): ?>
                    <li><time datetime="<?= esc((string) $run['started_at'], 'attr') ?>"><?= esc((string) $run['started_at']) ?></time>
                        · <?= esc(lang('Sources.runStatus.' . $run['status'])) ?> · <?= (int) $run['items_found'] ?> / +<?= (int) $run['items_added'] ?>
                        <?= $run['message'] === null ? '' : '· ' . esc((string) $run['message']) ?></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
        <div class="mt-2"><?= $post($base . '/scan', lang('Sources.web.scanNow')) ?></div>
    </section>
</div>

<div class="col-lg-5">
    <section class="pms-panel">
        <h2 class="h5"><?= esc(lang('Sources.web.latestItems')) ?></h2>
        <?php if ($items === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Sources.web.noItems')) ?></p>
        <?php else: ?>
            <ul class="list-unstyled small mb-0">
                <?php foreach ($items as $item): ?>
                    <li dir="auto"><?= esc($item['name'] . ($item['season_number'] === null ? '' : sprintf(' S%02dE%02d', (int) $item['season_number'], (int) $item['episode_number']))) ?>
                        <span class="text-body-secondary">· <?= esc(lang('Sources.match.' . $item['match_status'])) ?></span></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
</div>
</div>
<details class="pms-panel mt-3 border-danger">
    <summary class="h5 mb-0"><?= esc(lang('Sources.web.delete')) ?></summary>
    <form method="post" action="<?= $base ?>/delete" class="mt-3">
        <?= csrf_field() ?>
        <p class="small text-body-secondary"><?= esc(lang('Sources.web.deleteHelp')) ?></p>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="confirm_delete" name="confirm" value="1" required>
            <label class="form-check-label" for="confirm_delete"><?= esc(lang('Sources.web.deleteConfirm')) ?></label>
        </div>
        <button class="btn btn-danger" type="submit"><?= esc(lang('Sources.web.delete')) ?></button>
    </form>
</details>
<?= $this->endSection() ?>
