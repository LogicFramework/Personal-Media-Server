<?php
/**
 * Variables: $state ("noTmdb", "preparing", "checking", "ready"), $sections, $page, $pages, $total, $kind
 * (null, "movie" or "show"), $wanted (the text of the link to that list), $undo (what the last button did and how to take it back, or null).
 */
$query = static fn (array $extra): string => '/suggestions' . (($q = http_build_query(array_filter(['kind' => $kind] + $extra))) === '' ? '' : '?' . $q);
$from  = $query(['page' => $page > 1 ? $page : null]);
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<link rel="stylesheet" href="<?= esc(asset('/assets/css/discover.css'), 'attr') ?>">
<script type="module" src="<?= esc(asset('/assets/js/discover.js'), 'attr') ?>"></script>
<h1 class="h3 mb-1"><?= esc(lang('Discovery.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Discovery.lede')) ?></p>
<p class="d-flex flex-wrap gap-3 small">
    <a href="/suggestions/wanted" data-discover-wanted><?= esc($wanted) ?></a>
    <a href="/suggestions/hidden"><?= esc(lang('Discovery.links.hidden')) ?></a>
</p>

<div data-discover-status role="status" data-undo-label="<?= esc(lang('Discovery.undo'), 'attr') ?>">
    <?php if (is_array($undo)): ?>
        <div class="alert alert-info d-flex flex-wrap align-items-center gap-2">
            <span class="me-auto"><?= esc($undo['message']) ?></span>
            <?= view('Modules\Discovery\Views\buttons', ['kind' => $undo['kind'], 'tmdbId' => $undo['tmdbId'], 'name' => $undo['message'], 'actions' => [$undo['action']], 'from' => $from, 'label' => lang('Discovery.undo')], ['saveData' => false]) ?>
        </div>
    <?php endif ?>
</div>

<nav class="mb-3" aria-label="<?= esc(lang('Discovery.kinds'), 'attr') ?>">
    <ul class="nav nav-pills">
        <?php foreach ([null => 'all', 'movie' => 'movies', 'show' => 'shows'] as $value => $label): ?>
            <?php $here = $kind === ($value === '' ? null : $value) ?>
            <li class="nav-item">
                <a class="nav-link<?= $here ? ' active' : '' ?>" href="<?= esc('/suggestions' . ($value === '' ? '' : '?kind=' . $value)) ?>"<?= $here ? ' aria-current="page"' : '' ?>><?= esc(lang('Discovery.' . $label)) ?></a>
            </li>
        <?php endforeach ?>
    </ul>
</nav>

<?php if ($state === 'noTmdb'): ?>
    <p class="pms-panel"><?= esc(lang('Discovery.noTmdb')) ?></p>
<?php elseif ($state === 'preparing'): ?>
    <p class="pms-panel"><?= esc(lang('Discovery.preparing')) ?></p>
<?php elseif ($state === 'checking'): ?>
    <p class="pms-panel"><?= esc(lang('Discovery.checking')) ?></p>
<?php elseif ($sections === []): ?>
    <p class="pms-panel"><?= esc(lang('Discovery.empty')) ?></p>
<?php else: ?>
    <?php foreach ($sections as $index => $section): ?>
        <section class="mb-4" data-suggestions aria-labelledby="discover-section-<?= $index ?>">
            <h2 class="pms-section-title" id="discover-section-<?= $index ?>" dir="auto"><?= esc($section['heading']) ?></h2>
            <div class="pms-suggestions">
                <?php foreach ($section['items'] as $item): ?>
                    <?= view('Modules\Discovery\Views\suggestion', ['item' => $item, 'from' => $from], ['saveData' => false]) ?>
                <?php endforeach ?>
            </div>
        </section>
    <?php endforeach ?>
    <?php if ($pages > 1): ?>
        <nav class="d-flex align-items-center gap-3" aria-label="<?= esc(lang('Discovery.pageOf', [$page, $pages]), 'attr') ?>">
            <?php if ($page > 1): ?>
                <a class="btn btn-sm btn-quiet" href="<?= esc($query(['page' => $page - 1 > 1 ? $page - 1 : null])) ?>"><?= esc(lang('Discovery.previous')) ?></a>
            <?php endif ?>
            <span class="small text-body-secondary"><?= esc(lang('Discovery.pageOf', [$page, $pages])) ?></span>
            <?php if ($page < $pages): ?>
                <a class="btn btn-sm btn-quiet" href="<?= esc($query(['page' => $page + 1])) ?>"><?= esc(lang('Discovery.next')) ?></a>
            <?php endif ?>
        </nav>
    <?php endif ?>
<?php endif ?>
<?= $this->endSection() ?>
