<?php /** Variables: $featured, $continue, $recent. */ ?>
<?= $this->extend('layouts/main') ?>

<?php $ambient = $featured['card']->poster ?? $featured['backdrop'] ?? null ?>
<?php if ($ambient !== null): ?>
    <?= $this->section('ambient') ?><img src="<?= esc($ambient, 'attr') ?>" alt="" decoding="async"><?= $this->endSection() ?>
<?php endif ?>

<?= $this->section('content') ?>
<?php if ($featured === null): ?>
    <?= view('components/empty', ['symbol' => 'movie', 'heading' => lang('App.home.title'), 'text' => lang('Browse.home.empty'), 'setup' => true], ['saveData' => false]) ?>
<?php else: ?>
    <?php $card = $featured['card'] ?>
    <section class="pms-hero pms-art pms-art-<?= $card->id % 8 + 1 ?><?= $featured['backdrop'] === null ? ' pms-hero-plain' : '' ?>" aria-labelledby="featured">
        <?php if ($featured['backdrop'] !== null): ?>
            <img src="<?= esc($featured['backdrop'], 'attr') ?>" alt="">
            <span class="pms-scrim"></span>
        <?php elseif ($card->poster !== null): ?>
            <span class="pms-art pms-poster pms-hero-poster"><img src="<?= esc($card->poster, 'attr') ?>" alt=""></span>
        <?php endif ?>
        <div class="pms-hero-text align-self-start">
            <h1 id="featured" class="text-break" dir="auto"><?= esc($card->name) ?></h1>
            <p class="mb-2">
                <?= esc(implode(' · ', array_filter([
                    (string) $card->episode,
                    (string) $card->year,
                    $card->minutesLeft === null ? '' : lang('Browse.minutesLeft', [$card->minutesLeft]),
                ]))) ?>
            </p>
            <?php if ($featured['overview'] !== null && $featured['overview'] !== ''): ?>
                <p class="pms-clamp mb-3" dir="auto"><?= esc($featured['overview']) ?></p>
            <?php endif ?>
            <div class="d-flex flex-wrap gap-2">
                <?php if ($featured['playFileId'] !== null): ?>
                    <a class="btn btn-primary" href="/play/<?= $featured['playFileId'] ?>">
                        <?= icon('play') ?><?= esc(lang($card->percent === null ? 'Browse.play' : 'Browse.resume')) ?>
                    </a>
                <?php endif ?>
                <a class="btn btn-quiet" href="<?= esc($card->url) ?>"><?= esc(lang('Browse.details')) ?></a>
            </div>
        </div>
    </section>
    <?php if ($continue !== []): ?>
        <?= view('Modules\Browse\Views\row', [
            'id'      => 'row-continue',
            'heading' => lang('Browse.home.continue'),
            'cards'   => $continue,
            'quick'   => true,
            'links'   => ['/history' => lang('Browse.home.history')],
        ], ['saveData' => false]) ?>
    <?php endif ?>
    <?php if ($recent !== []): ?>
        <?= view('Modules\Browse\Views\row', [
            'id'      => 'row-recent',
            'heading' => lang('Browse.home.recent'),
            'cards'   => $recent,
            'quick'   => false,
            'links'   => ['/movies?sort=added' => lang('App.nav.movies'), '/shows?sort=added' => lang('App.nav.shows')],
        ], ['saveData' => false]) ?>
    <?php endif ?>
<?php endif ?>
<?= $this->endSection() ?>
