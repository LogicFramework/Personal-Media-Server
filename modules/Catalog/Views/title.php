<?php /** One movie or show. Variables: $item, $nav, $files (movie), $seasons (show), $poster, $correct. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<a class="btn btn-link px-0" href="/<?= esc($nav, 'attr') ?>"><?= icon('back') ?> <?= esc(lang('App.nav.' . $nav)) ?></a>
<?php $year = $item->releaseDate === null ? $item->year : (int) substr($item->releaseDate, 0, 4) ?>
<div class="d-flex flex-wrap align-items-start gap-3 mb-3">
    <?php if ($poster !== null): ?>
        <span class="pms-art pms-poster"><img src="<?= esc($poster, 'attr') ?>" alt=""></span>
    <?php endif ?>
    <div class="pms-title-text">
        <h1 class="h3 mb-1 text-break" dir="auto"><?= esc($item->name) ?></h1>
        <?php if ($item->originalName !== null && $item->originalName !== $item->name): ?>
            <p class="mb-1 text-body-secondary text-break" dir="auto"><?= esc($item->originalName) ?></p>
        <?php endif ?>
        <?php if ($year !== null): ?>
            <p class="text-body-secondary"><?= $year ?></p>
        <?php endif ?>
        <?php if ($item->overview !== null): ?>
            <p class="mb-0 text-break" dir="auto"><?= esc($item->overview) ?></p>
        <?php endif ?>
        <?php if ($correct): ?>
            <p class="mt-2 mb-0"><a href="/admin/titles/<?= $item->id ?>/match"><?= esc(lang('Catalog.correction.open')) ?></a></p>
        <?php endif ?>
    </div>
</div>

<?php if ($files !== []): ?>
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Catalog.files')) ?></h2>
        <?= view('Modules\Catalog\Views\files', ['files' => $files, 'correct' => $correct], ['saveData' => false]) ?>
    </section>
<?php endif ?>

<?php foreach ($seasons as $number => $episodes): ?>
    <section class="pms-panel mb-3" id="season-<?= $number ?>">
        <h2 class="h5"><?= esc($number === 0 ? lang('Catalog.specials') : lang('Catalog.season', [$number])) ?></h2>
        <ul class="list-group list-group-flush">
            <?php foreach ($episodes as ['episode' => $episode, 'files' => $episodeFiles]): ?>
                <li class="list-group-item bg-transparent px-0">
                    <h3 class="h6 mb-1">
                        <?= esc(lang('Catalog.episode', [$episode->episodeNumber])) ?>
                        <?php if ($episode->name !== ''): ?>
                            <span class="d-block fw-normal text-break" dir="auto"><?= esc($episode->name) ?></span>
                        <?php endif ?>
                    </h3>
                    <?= view('Modules\Catalog\Views\files', ['files' => $episodeFiles, 'correct' => $correct], ['saveData' => false]) ?>
                </li>
            <?php endforeach ?>
        </ul>
    </section>
<?php endforeach ?>
<?= $this->endSection() ?>
