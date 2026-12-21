<?php
/**
 * Top of a movie or show page. Variables: $item, $nav, $poster, $backdrop, $facts (list of strings) and,
 * optionally, $logo (the title drawn as a picture) and $extras (TitleFacts::extrasOf()).
 */
$year   = $item->releaseYear();
$logo ??= null;
$extras ??= [];
$name   = $extras['name'] ?? $item->name;
$status = $extras['status'] ?? null;
// What a show is doing now; a movie's status ("released") says nothing its year does not.
$airing = array_filter([
    $item->kind->value !== 'show' || $status === null || lang('Browse.title.status.' . $status) === 'Browse.title.status.' . $status ? '' : lang('Browse.title.status.' . $status),
    (string) ($extras['network'] ?? ''),
    ($extras['nextAirDate'] ?? null) === null ? '' : lang('Browse.title.nextEpisode', [$extras['nextAirDate']]),
], static fn (string $fact): bool => $fact !== '');
?>
<a class="pms-back" href="/<?= esc($nav, 'attr') ?>"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('App.nav.' . $nav)) ?></a>
<div class="pms-heading<?= $backdrop === null ? '' : ' pms-heading-art' ?>">
    <?php if ($backdrop !== null): ?>
        <div class="pms-art pms-art-<?= $item->id % 8 + 1 ?> pms-backdrop"><img src="<?= esc($backdrop, 'attr') ?>" alt=""></div>
    <?php endif ?>
    <div class="pms-heading-row">
        <?php if ($poster !== null): ?>
            <span class="pms-art pms-poster pms-poster-page"><img src="<?= esc($poster, 'attr') ?>" alt=""></span>
        <?php endif ?>
        <div class="pms-heading-text">
            <?php if ($logo !== null): ?>
                <h1 class="mb-2"><img class="pms-logo" src="<?= esc($logo, 'attr') ?>" alt="<?= esc($name, 'attr') ?>"></h1>
            <?php else: ?>
                <h1 class="h3 mb-1 text-break" dir="auto"><?= esc($name) ?></h1>
            <?php endif ?>
            <?php if (($extras['tagline'] ?? null) !== null): ?>
                <p class="mb-1 small fst-italic text-body-secondary text-break" dir="auto"><?= esc($extras['tagline']) ?></p>
            <?php endif ?>
            <?php if ($item->originalName !== null && $item->originalName !== $name): ?>
                <p class="mb-1 text-body-secondary text-break" dir="auto"><?= esc($item->originalName) ?></p>
            <?php endif ?>
            <p class="text-body-secondary mb-0">
                <?= esc(implode(' · ', array_filter([
                    (string) $year,
                    ...$facts,
                    $item->rating > 0 ? lang('Browse.title.rating', [$item->rating]) : '',
                ], static fn (string $fact): bool => $fact !== ''))) ?>
                <?php if ($item->contentRating !== null): ?>
                    <?php $ratingText = $item->ratingAge === null ? lang('Browse.title.ratingUnknown') : lang('Browse.title.ratingAge', [$item->ratingAge]) ?>
                    <span class="pms-rating ms-1" title="<?= esc($ratingText, 'attr') ?>"><span class="visually-hidden"><?= esc(lang('Browse.title.ageRating')) ?> </span><?= esc($item->contentRating) ?><span class="visually-hidden">, <?= esc($ratingText) ?></span></span>
                <?php endif ?>
            </p>
            <?php if ($airing !== []): ?>
                <p class="text-body-secondary mb-0" dir="auto"><?= esc(implode(' · ', $airing)) ?></p>
            <?php endif ?>
        </div>
    </div>
</div>
