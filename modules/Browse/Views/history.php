<?php /** Variables: $history, $page, $pages. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3 mb-3"><?= esc(lang('Browse.history.title')) ?></h1>
<p class="small text-body-secondary"><?= esc(lang('Browse.history.adminSees')) ?></p>
<p class="small"><a href="/requests"><?= esc(lang('Browse.requests.link')) ?></a></p>

<?php if ($history === []): ?>
    <p class="pms-panel text-center"><?= esc(lang('Browse.history.empty')) ?></p>
<?php else: ?>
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
                    <span><?= esc(lang($row['completed'] ? 'Browse.history.completed' : 'Browse.history.stopped')) ?></span>
                </span>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>

<?= view('Modules\Browse\Views\pager', ['page' => $page, 'pages' => $pages, 'path' => '/history', 'query' => []], ['saveData' => false]) ?>
<?= $this->endSection() ?>
