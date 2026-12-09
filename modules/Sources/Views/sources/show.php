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
            <?= $password('resume') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.web.resume')) ?></button>
        </form>
    </section>
<?php endif ?>

<div class="row g-3 align-items-start">
<div class="col-lg-7">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Sources.web.shows')) ?></h2>
        <p class="small text-body-secondary"><?= esc(lang('Sources.web.showsHelp')) ?></p>
        <form method="post" action="<?= $base ?>/shows" class="mb-3">
            <?= csrf_field() ?>
            <label class="form-label" for="show_url"><?= esc(lang('Sources.web.showUrl')) ?></label>
            <div class="input-group">
                <input class="form-control" id="show_url" name="url" type="url" maxlength="500" required dir="ltr" placeholder="<?= esc($source['base_url'], 'attr') ?>…">
                <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.web.showAdd')) ?></button>
            </div>
            <?= $password('show') ?>
        </form>
        <?php foreach ($showPages as $pageUrl): ?>
            <form method="post" action="<?= $base ?>/shows/remove" class="d-flex flex-wrap align-items-center justify-content-between gap-2 small mb-1">
                <?= csrf_field() ?>
                <input type="hidden" name="url" value="<?= esc($pageUrl, 'attr') ?>">
                <span class="text-break" dir="ltr"><?= esc($pageUrl) ?></span>
                <button class="btn btn-sm btn-outline-secondary" type="submit"><?= esc(lang('Sources.web.showRemove')) ?></button>
            </form>
        <?php endforeach ?>
        <?php if ($shows !== []): ?>
            <h3 class="h6 mt-3"><?= esc(lang('Sources.web.showsFound')) ?></h3>
            <ul class="list-group list-group-flush">
                <?php foreach ($shows as $show): ?>
                    <li class="list-group-item bg-transparent px-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span dir="auto"><strong><?= esc($show['name']) ?></strong>
                            <span class="small text-body-secondary"><?= esc(lang('Sources.web.showEpisodes', [$show['episodes']])) ?></span></span>
                        <?php if (in_array(mb_strtolower($show['name']), $following, true)): ?>
                            <a class="btn btn-sm btn-outline-secondary" href="/following"><?= esc(lang('Sources.web.followingNow')) ?></a>
                        <?php else: ?>
                            <form method="post" action="/following" class="d-inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="name" value="<?= esc($show['name'], 'attr') ?>">
                                <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Sources.web.follow')) ?></button>
                            </form>
                        <?php endif ?>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>

    <details class="pms-panel mb-3">
        <summary class="h5 mb-0"><?= esc(lang('Sources.web.settings')) ?></summary>
        <form method="post" action="<?= $base ?>" class="mt-3">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="name"><?= esc(lang('Sources.web.name')) ?></label>
                <input class="form-control" id="name" name="name" maxlength="80" required value="<?= esc($source['name'], 'attr') ?>">
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="enabled" name="enabled" value="1" <?= $flag($source['enabled']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="enabled"><?= esc(lang('Sources.web.enabled')) ?></label>
            </div>
            <div class="mb-3">
                <label class="form-label" for="interval"><?= esc(lang('Sources.web.interval')) ?></label>
                <input class="form-control" id="interval" name="interval" type="number" inputmode="numeric" min="60" max="10080" required value="<?= (int) $source['scan_interval_minutes'] ?>">
            </div>
            <div class="mb-3">
                <label class="form-label" for="hosts"><?= esc(lang('Sources.web.hosts')) ?></label>
                <textarea class="form-control" id="hosts" name="hosts" rows="2" dir="ltr"><?= esc($hosts) ?></textarea>
                <div class="form-text"><?= esc(lang('Sources.web.hostsHelp')) ?></div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="feeds"><?= esc(lang('Sources.web.feeds')) ?></label>
                <textarea class="form-control" id="feeds" name="feeds" rows="2" dir="ltr"><?= esc($feeds) ?></textarea>
                <div class="form-text"><?= esc(lang('Sources.web.feedsHelp')) ?></div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="pages"><?= esc(lang('Sources.web.pages')) ?></label>
                <textarea class="form-control" id="pages" name="pages" rows="3" dir="ltr"><?= esc($pages) ?></textarea>
                <div class="form-text"><?= esc(lang('Sources.web.pagesHelp')) ?></div>
            </div>
            <h3 class="h6"><?= esc(lang('Sources.web.aiTitle')) ?></h3>
            <p class="small text-body-secondary"><?= esc(lang('Sources.web.aiHelp')) ?></p>
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" id="ai_allowed" name="ai_allowed" value="1" <?= $flag($source['ai_allowed']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="ai_allowed"><?= esc(lang('Sources.web.aiAllowed')) ?></label>
            </div>
            <div class="mb-2">
                <label class="form-label" for="ai_provider_id"><?= esc(lang('Sources.web.aiProvider')) ?></label>
                <select class="form-select" id="ai_provider_id" name="ai_provider_id">
                    <option value=""><?= esc(lang('Sources.web.noProvider')) ?></option>
                    <?php foreach ($providers as $provider): ?>
                        <option value="<?= (int) $provider['id'] ?>" <?= (int) $source['ai_provider_id'] === (int) $provider['id'] ? 'selected' : '' ?>><?= esc($provider['label'] . ' · ' . $provider['model']) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="auto_activate" name="auto_activate" value="1" <?= $flag($source['auto_activate']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="auto_activate"><?= esc(lang('Sources.web.autoActivate')) ?></label>
                <div class="form-text"><?= esc(lang('Sources.web.autoActivateHelp')) ?></div>
            </div>
            <?= $password('settings') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.web.save')) ?></button>
        </form>
    </details>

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
                                <?= $password('activate-' . (int) $set['id']) ?>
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
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Sources.web.downloads')) ?></h2>
        <p class="small text-body-secondary"><?= esc(lang('Sources.web.downloadsHelp')) ?></p>
        <?php if (! $downloads): ?>
            <p class="small text-warning-emphasis"><?= esc(lang('Sources.web.downloadsSwitchedOff')) ?></p>
        <?php endif ?>
        <?php if ($terms !== null && $terms['authorized']): ?>
            <p><?= esc(lang('Sources.web.authorizedFor', [lang('Sources.basis.' . $terms['basis'])])) ?><br>
                <span class="small text-break" dir="ltr"><?= esc(implode(', ', $terms['hosts'])) ?></span></p>
            <form method="post" action="<?= $base ?>/downloads/revoke"><?= csrf_field() ?>
                <?= $password('revoke') ?>
                <button class="btn btn-outline-danger btn-sm" type="submit"><?= esc(lang('Sources.web.revokeDownload')) ?></button>
            </form>
        <?php else: ?>
            <form method="post" action="<?= $base ?>/downloads/authorize"><?= csrf_field() ?>
                <div class="mb-2">
                    <label class="form-label" for="basis"><?= esc(lang('Sources.web.basis')) ?></label>
                    <select class="form-select" id="basis" name="basis" required>
                        <?php foreach ($bases as $basis): ?>
                            <option value="<?= $basis ?>"><?= esc(lang('Sources.basis.' . $basis)) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label" for="download_hosts"><?= esc(lang('Sources.web.downloadHosts')) ?></label>
                    <textarea class="form-control" id="download_hosts" name="download_hosts" rows="2" dir="ltr" required></textarea>
                </div>
                <?= $password('authorize') ?>
                <button class="btn btn-primary btn-sm" type="submit"><?= esc(lang('Sources.web.authorize')) ?></button>
            </form>
        <?php endif ?>
        <?php if ($tasks !== []): ?>
            <h3 class="h6 mt-3"><?= esc(lang('Sources.web.tasks')) ?></h3>
            <ul class="list-unstyled small mb-0">
                <?php foreach ($tasks as $task): ?>
                    <li class="mb-1">
                        <span dir="auto"><?= esc($task['name'] . ($task['season_number'] === null ? '' : sprintf(' S%02dE%02d', (int) $task['season_number'], (int) $task['episode_number']))) ?></span>
                        · <?= esc(lang('Sources.taskStatus.' . $task['status'])) ?><?= $task['error'] === null ? '' : ' (' . esc((string) $task['error']) . ')' ?>
                        <?php if ($task['status'] === 'awaiting_approval'): ?>
                            <form method="post" action="<?= $base ?>/tasks/<?= (int) $task['id'] ?>/approve" class="d-inline"><?= csrf_field() ?>
                                <?= $password('task-' . (int) $task['id']) ?>
                                <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Sources.web.approve')) ?></button>
                            </form>
                        <?php endif ?>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>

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
<?= $this->endSection() ?>
