<?php
/** Top of a movie or show page. Variables: $item, $nav, $poster, $backdrop, $facts (list of strings). */
$year = $item->releaseYear();
?>
<a class="pms-back" href="/<?= esc($nav, 'attr') ?>"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('App.nav.' . $nav)) ?></a>
<?php if ($backdrop !== null): ?>
    <div class="pms-art pms-art-<?= $item->id % 8 + 1 ?> pms-backdrop mb-3"><img src="<?= esc($backdrop, 'attr') ?>" alt=""></div>
<?php endif ?>
<div class="d-flex flex-wrap align-items-start gap-3 mb-3">
    <?php if ($poster !== null): ?>
        <span class="pms-art pms-poster pms-poster-page"><img src="<?= esc($poster, 'attr') ?>" alt=""></span>
    <?php endif ?>
    <div class="pms-title-text">
        <h1 class="h3 mb-1 text-break" dir="auto"><?= esc($item->name) ?></h1>
        <?php if ($item->originalName !== null && $item->originalName !== $item->name): ?>
            <p class="mb-1 text-body-secondary text-break" dir="auto"><?= esc($item->originalName) ?></p>
        <?php endif ?>
        <p class="text-body-secondary mb-0">
            <?= esc(implode(' · ', array_filter([
                (string) $year,
                ...$facts,
                $item->rating > 0 ? lang('Browse.title.rating', [$item->rating]) : '',
                (string) $item->contentRating,
            ], static fn (string $fact): bool => $fact !== ''))) ?>
        </p>
    </div>
</div>
