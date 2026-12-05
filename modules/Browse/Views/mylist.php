<?php /** Variables: $tab, $tabs, $cards, $history, $page, $pages. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3 mb-3"><?= esc(lang('App.nav.mylist')) ?></h1>
<nav class="mb-3" aria-label="<?= esc(lang('App.nav.mylist'), 'attr') ?>">
    <ul class="nav nav-pills gap-1">
        <?php foreach ($tabs as $name): ?>
            <li class="nav-item">
                <a class="nav-link<?= $tab === $name ? ' active' : '' ?>" <?= $tab === $name ? 'aria-current="page"' : '' ?>
                   href="/my-list?tab=<?= $name ?>"><?= esc(lang('Browse.mylist.tabs.' . $name)) ?></a>
            </li>
        <?php endforeach ?>
    </ul>
</nav>

<?php if ($cards === [] && $history === []): ?>
    <p class="pms-panel text-center"><?= esc(lang('Browse.mylist.empty.' . $tab)) ?></p>
<?php elseif ($tab === 'history'): ?>
    <ul class="list-group">
        <?php foreach ($history as $row): ?>
            <?php
            $item = $row['title'];
            $name = $item['show'] === null
                ? $item['name']
                : trim($item['show']['name'] . ' · ' . lang('Browse.code', [(int) $item['season_number'], (int) $item['episode_number']]) . ' ' . $item['name']);
            ?>
            <li class="list-group-item">
                <a class="d-block text-break" dir="auto" href="/titles/<?= $item['id'] ?>"><?= esc($name) ?></a>
                <span class="d-flex flex-wrap column-gap-3 small text-body-secondary">
                    <time datetime="<?= esc($row['ended_at'], 'attr') ?>"><?= esc($row['at']->toLocalizedString('d MMM yyyy, HH:mm')) ?></time>
                    <span><?= esc(lang($row['completed'] ? 'Browse.mylist.completed' : 'Browse.mylist.stopped')) ?></span>
                </span>
            </li>
        <?php endforeach ?>
    </ul>
<?php else: ?>
    <div class="pms-grid">
        <?php foreach ($cards as $card): ?>
            <div>
                <?= view('Modules\Browse\Views\card', ['card' => $card, 'quick' => false], ['saveData' => false]) ?>
                <?= view('Modules\Browse\Views\mark', [
                    'titleId' => $card->id,
                    'action'  => $tab === 'favorites' ? 'favorite' : 'watchlist',
                    'value'   => '0',
                    'label'   => lang('Browse.mylist.remove'),
                    'symbol'  => 'close',
                    'pressed' => null,
                    'hint'    => lang('Browse.mylist.removeTitle', [$card->name]),
                    'from'    => $tab,
                ], ['saveData' => false]) ?>
            </div>
        <?php endforeach ?>
    </div>
<?php endif ?>

<?= view('Modules\Browse\Views\pager', ['page' => $page, 'pages' => $pages, 'path' => '/my-list', 'query' => ['tab' => $tab]], ['saveData' => false]) ?>
<?= $this->endSection() ?>
