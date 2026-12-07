<?php /** Variables: $featured, $continue, $recent, $isAdmin. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?php if ($featured === null): ?>
    <?php if ($isAdmin): ?>
        <section class="pms-panel pms-wide" aria-labelledby="setup">
            <h1 class="h3" id="setup"><?= esc(lang('Browse.home.setup.title')) ?></h1>
            <p class="text-body-secondary"><?= esc(lang('Browse.home.setup.intro')) ?></p>
            <ol class="ps-3 mb-4">
                <li><?= esc(lang('Browse.home.setup.library')) ?></li>
                <li><?= esc(lang('Browse.home.setup.scan')) ?></li>
                <li><?= esc(lang('Browse.home.setup.watch')) ?></li>
            </ol>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-primary" href="/libraries/new"><?= icon('plus') ?><?= esc(lang('Browse.home.setup.add')) ?></a>
                <a class="btn btn-quiet" href="/admin/health"><?= esc(lang('Browse.home.setup.health')) ?></a>
            </div>
        </section>
    <?php else: ?>
    <?= view('components/empty', ['symbol' => 'movie', 'heading' => lang('App.home.title'), 'text' => lang('Browse.home.empty')], ['saveData' => false]) ?>
    <?php endif ?>
<?php else: ?>
    <?php $card = $featured['card'] ?>
    <section class="pms-hero pms-art pms-art-<?= $card->id % 8 + 1 ?>" aria-labelledby="featured">
        <?php if ($featured['backdrop'] !== null): ?>
            <img src="<?= esc($featured['backdrop'], 'attr') ?>" alt="">
            <span class="pms-scrim"></span>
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
            'links'   => ['/my-list?tab=history' => lang('Browse.home.history')],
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
