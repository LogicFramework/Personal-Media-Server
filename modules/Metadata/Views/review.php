<?php /** Titles waiting for a decision. Variables: $items, $count, $page, $pages, $text, $found, $foundMatches. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => 'review'], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Catalog.correction.review')) ?></h1>
<?= view('Modules\Catalog\Views\admin\tabs', ['current' => 'titles'], ['saveData' => false]) ?>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Metadata.web.findTitle')) ?></h2>
    <form method="get" action="/admin/review" class="d-flex gap-2 mb-2" role="search">
        <label class="visually-hidden" for="review-q"><?= esc(lang('Metadata.web.findLabel')) ?></label>
        <input class="form-control" id="review-q" type="search" name="q" maxlength="200" value="<?= esc($text, 'attr') ?>" placeholder="<?= esc(lang('Metadata.web.findLabel'), 'attr') ?>">
        <button class="btn btn-primary" type="submit"><?= esc(lang('Metadata.web.find')) ?></button>
    </form>
    <?php if ($found === null): ?>
        <p class="small text-body-secondary mb-0"><?= esc(lang('Metadata.web.findHelp')) ?></p>
    <?php elseif ($found === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Metadata.web.findNone')) ?></p>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($found as $hit): ?>
                <li class="list-group-item bg-transparent px-0 d-flex justify-content-between align-items-center gap-3">
                    <span class="text-break" dir="auto"><?= esc($hit->name) ?><?= $hit->year === null ? '' : ' (' . $hit->year . ')' ?>
                        <span class="d-block small text-body-secondary">
                            <?= esc(lang('Metadata.web.kinds.' . $hit->kind->value)) ?> ·
                            <?= esc(lang('Metadata.web.states.' . $hit->metadataState->value)) ?><?= $hit->matchLocked ? ' · ' . esc(lang('Metadata.web.byHand')) : '' ?><?= $hit->tmdbId === null ? '' : ' · ' . esc(lang('Metadata.web.number', [(string) $hit->tmdbId])) ?><?php $reason = $foundMatches[$hit->id]['reason'] ?? null; ?><?= $reason === null ? '' : ' · ' . esc(lang('Metadata.reasons.' . $reason)) ?>
                        </span>
                    </span>
                    <a class="btn btn-sm btn-outline-primary flex-shrink-0" href="/admin/titles/<?= $hit->id ?>/match"><?= esc(lang('Catalog.correction.correct')) ?></a>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>
<section class="pms-panel">
    <h2 class="h5"><?= esc(lang('Metadata.web.waiting', [$count])) ?></h2>
    <?php if ($items === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Catalog.correction.none')) ?> <?= esc(lang('Metadata.web.noneSearch')) ?></p>
    <?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($items as $item): ?>
            <li class="list-group-item bg-transparent px-0 d-flex justify-content-between align-items-center gap-3">
                <span class="text-break" dir="auto"><?= esc($item->title->name) ?><?= $item->title->year === null ? '' : ' (' . $item->title->year . ')' ?>
                    <span class="d-block small text-body-secondary"><?= esc(lang('Metadata.reasons.' . ($item->reason ?? 'none'))) ?></span>
                </span>
                <a class="btn btn-sm btn-outline-primary flex-shrink-0" href="/admin/titles/<?= $item->title->id ?>/match"><?= esc(lang('Catalog.correction.correct')) ?></a>
            </li>
        <?php endforeach ?>
    </ul>
    <?php if ($pages > 1): ?>
        <nav class="d-flex align-items-center justify-content-between gap-3 mt-3" aria-label="<?= esc(lang('Catalog.pages'), 'attr') ?>">
            <?php if ($page > 1): ?>
                <a class="btn btn-quiet" rel="prev" href="/admin/review?page=<?= $page - 1 ?>"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Catalog.previous')) ?></a>
            <?php else: ?>
                <span></span>
            <?php endif ?>
            <span class="small text-body-secondary"><?= esc(lang('Catalog.pageOf', [$page, $pages])) ?></span>
            <?php if ($page < $pages): ?>
                <a class="btn btn-quiet" rel="next" href="/admin/review?page=<?= $page + 1 ?>"><?= esc(lang('Catalog.next')) ?><span class="pms-flip d-inline-flex"><?= icon('chevron') ?></span></a>
            <?php else: ?>
                <span></span>
            <?php endif ?>
        </nav>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
