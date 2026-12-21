<?php /** Variables: $slides, $continue, $recent, $unwatchedEpisodes, $unwatchedMovies, $genres, $missing. */ ?>
<?= $this->extend('layouts/main') ?>

<?php $ambient = $slides[0]['card']->poster ?? $slides[0]['backdrop'] ?? null ?>
<?php if ($ambient !== null): ?>
    <?= $this->section('ambient') ?><img src="<?= esc($ambient, 'attr') ?>" alt="" decoding="async"><?= $this->endSection() ?>
<?php endif ?>

<?= $this->section('content') ?>
<?php if ($slides === []): ?>
    <?= view('components/empty', ['symbol' => 'movie', 'heading' => lang('App.home.title'), 'text' => lang('Browse.home.empty'), 'setup' => true], ['saveData' => false]) ?>
<?php else: ?>
    <?php $count = count($slides) ?>
    <?php /* The addresses carry the time each file last changed, so a browser never keeps an older copy. */ ?>
    <link rel="stylesheet" href="/assets/css/hero-slider.css?v=<?= (int) @filemtime(FCPATH . 'assets/css/hero-slider.css') ?>">
    <script type="module" src="/assets/js/hero-slider.js?v=<?= (int) @filemtime(FCPATH . 'assets/js/hero-slider.js') ?>"></script>
    <section id="home-slider" class="pms-hs" data-pms-slider aria-roledescription="carousel" aria-label="<?= esc(lang('Browse.slider.label'), 'attr') ?>">
        <div class="pms-hs-stage" data-slides data-bs-theme="dark">
            <?php foreach ($slides as $index => $slide): ?>
                <?= view('Modules\Browse\Views\slide', ['slide' => $slide, 'index' => $index, 'count' => $count], ['saveData' => false]) ?>
            <?php endforeach ?>
        </div>
        <?php if ($count > 1): ?>
            <?php /* The script shows the bar: without it the first title stays, with nothing to press. */ ?>
            <div class="pms-hs-bar" data-slider-bar hidden>
                <button type="button" class="pms-hs-arrow pms-hs-prev" data-slider-step="-1" aria-label="<?= esc(lang('Browse.slider.previous'), 'attr') ?>"><?= icon('chevron') ?></button>
                <div class="pms-hs-tabs">
                    <?php foreach ($slides as $index => $slide): ?>
                        <button type="button" class="pms-hs-tab" data-slide-to="<?= $index ?>"<?= $index === 0 ? ' aria-current="true"' : '' ?>>
                            <span class="pms-hs-progress" aria-hidden="true"><span></span></span>
                            <span class="visually-hidden"><?= esc(lang('Browse.slider.goTo', [$index + 1])) ?>:</span>
                            <span class="pms-hs-name" dir="auto"><?= esc($slide['card']->name) ?></span>
                        </button>
                    <?php endforeach ?>
                </div>
                <button type="button" class="pms-hs-arrow pms-hs-next" data-slider-step="1" aria-label="<?= esc(lang('Browse.slider.next'), 'attr') ?>"><?= icon('chevron') ?></button>
                <button type="button" class="pms-hs-arrow pms-hs-toggle" data-slider-toggle aria-pressed="false"
                        data-label-pause="<?= esc(lang('Browse.slider.pause'), 'attr') ?>" data-label-play="<?= esc(lang('Browse.slider.play'), 'attr') ?>"
                        aria-label="<?= esc(lang('Browse.slider.pause'), 'attr') ?>"><?= icon('pause') ?></button>
            </div>
        <?php endif ?>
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
    <?php if ($unwatchedEpisodes !== []): ?>
        <?= view('Modules\Browse\Views\row', [
            'id'      => 'row-unwatched-episodes',
            'heading' => lang('Browse.home.unwatchedEpisodes'),
            'cards'   => $unwatchedEpisodes,
            'quick'   => true,
            'links'   => ['/shows?state=unwatched' => lang('Browse.home.seeAll')],
        ], ['saveData' => false]) ?>
    <?php endif ?>
    <?php if ($unwatchedMovies !== []): ?>
        <?= view('Modules\Browse\Views\row', [
            'id'      => 'row-unwatched-movies',
            'heading' => lang('Browse.home.unwatchedMovies'),
            'cards'   => $unwatchedMovies,
            'quick'   => false,
            'links'   => ['/movies?state=unwatched' => lang('Browse.home.seeAll')],
        ], ['saveData' => false]) ?>
    <?php endif ?>
    <?php if ($recent !== []): ?>
        <?= view('Modules\Browse\Views\row', [
            'id'      => 'row-recent',
            'heading' => lang('Browse.home.recent'),
            'cards'   => $recent,
            'quick'   => false,
            'links'   => ['/movies?sort=added' => lang('App.nav.short.movies'), '/shows?sort=added' => lang('App.nav.short.shows')],
        ], ['saveData' => false]) ?>
    <?php endif ?>
    <?php if (($missing ?? []) !== []): ?>
        <?= view('Modules\Browse\Views\row', [
            'id'      => 'row-missing',
            'heading' => lang('Browse.home.missing'),
            'cards'   => $missing,
            'quick'   => false,
            'links'   => ['/admin/episodes' => lang('Browse.home.missingAll')],
        ], ['saveData' => false]) ?>
    <?php endif ?>
    <?php foreach ($genres as $genre): ?>
        <?= view('Modules\Browse\Views\row', [
            'id'      => 'row-genre-' . $genre['id'],
            'heading' => $genre['name'],
            'cards'   => $genre['cards'],
            'quick'   => false,
            'links'   => ['/movies?genre=' . $genre['id'] => lang('App.nav.short.movies'), '/shows?genre=' . $genre['id'] => lang('App.nav.short.shows')],
        ], ['saveData' => false]) ?>
    <?php endforeach ?>
<?php endif ?>
<?= $this->endSection() ?>
