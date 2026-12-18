<?php
/**
 * One collection. Variables: $collection, $summary (CollectionCard), $cards (the
 * movies, in release order), $next (the card to go on with, or null), $poster,
 * $backdrop, $title, $nav.
 */
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<article class="pms-detail">
    <a class="pms-back" href="/collections"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('App.nav.collections')) ?></a>
    <?php if ($backdrop !== null): ?>
        <div class="pms-art pms-art-<?= $collection->id % 8 + 1 ?> pms-backdrop mb-3"><img src="<?= esc($backdrop, 'attr') ?>" alt=""></div>
    <?php endif ?>
    <div class="d-flex flex-wrap align-items-start gap-3 mb-3">
        <?php if ($poster !== null): ?>
            <span class="pms-art pms-poster pms-poster-page"><img src="<?= esc($poster, 'attr') ?>" alt=""></span>
        <?php endif ?>
        <div class="pms-title-text">
            <h1 class="h3 mb-1 text-break" dir="auto"><?= esc($collection->name) ?></h1>
            <p class="text-body-secondary mb-0">
                <?= esc(lang('Browse.collection.parts', [$summary->parts])) ?>
                · <?= esc(lang('Browse.collection.watchedOf', [$summary->watched, $summary->parts])) ?>
            </p>
        </div>
    </div>

    <?php if ($next !== null): ?>
        <a class="btn btn-primary btn-lg w-100 mb-3" href="/play/<?= $next->playFileId ?>">
            <?= icon('play') ?><?= esc(lang($next->percent === null ? 'Browse.collection.playNext' : 'Browse.collection.resume', [$next->name])) ?>
        </a>
    <?php endif ?>

    <?php if ($collection->overview !== null): ?>
        <section class="pms-panel mb-3" aria-labelledby="collection-overview">
            <h2 class="h5" id="collection-overview"><?= esc(lang('Browse.title.overview')) ?></h2>
            <p class="mb-0" dir="auto"><?= nl2br(esc($collection->overview)) ?></p>
        </section>
    <?php endif ?>

    <section aria-labelledby="collection-movies">
        <h2 class="pms-section-title" id="collection-movies"><?= esc(lang('Browse.collection.movies')) ?></h2>
        <p class="small text-body-secondary"><?= esc(lang('Browse.collection.onlyYours')) ?></p>
        <div class="pms-grid">
            <?php foreach ($cards as $card): ?>
                <?= view('Modules\Browse\Views\card', ['card' => $card, 'quick' => true], ['saveData' => false]) ?>
            <?php endforeach ?>
        </div>
    </section>

    <?php if (($missing ?? []) !== []): ?>
        <section class="mt-4" aria-labelledby="collection-missing">
            <h2 class="pms-section-title" id="collection-missing"><?= esc(lang('Browse.collection.missing', [count($missing)])) ?></h2>
            <ul class="list-group">
                <?php foreach ($missing as $part): ?>
                    <li class="list-group-item d-flex flex-wrap align-items-center column-gap-3">
                        <span class="text-break" dir="auto"><?= esc($part['name']) ?></span>
                        <span class="small text-body-secondary"><?= esc(substr($part['release_date'], 0, 4)) ?></span>
                        <span class="pms-tag pms-tag-warning ms-auto"><?= esc(lang('Browse.title.notOnServer')) ?></span>
                    </li>
                <?php endforeach ?>
            </ul>
        </section>
    <?php endif ?>
</article>
<?= $this->endSection() ?>
