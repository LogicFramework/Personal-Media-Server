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
    <?php
    /*
     * For now the slider compares five designs: the same title in each, so that only the design
     * differs (owner's request, 2026-12-21). The title is the first featured one that has both a
     * backdrop and a description. Once a design is chosen, each of $slides gets it.
     */
    $designs = 5;
    $demo    = $slides[0];

    foreach ($slides as $candidate) {
        if ($candidate['backdrop'] !== null && ($candidate['overview'] ?? '') !== '') {
            $demo = $candidate;
            break;
        }
    }

    $card  = $demo['card'];
    $facts = array_values(array_filter([
        (string) $card->episode,
        (string) $card->year,
        $card->minutesLeft === null ? '' : lang('Browse.minutesLeft', [$card->minutesLeft]),
    ]));
    ?>
    <?php /* The address carries the time the file last changed, so a browser never keeps an older copy. */ ?>
    <link rel="stylesheet" href="/assets/css/hero-slider.css?v=<?= (int) @filemtime(FCPATH . 'assets/css/hero-slider.css') ?>">
    <section id="home-slider" class="pms-hs" data-pms-slider aria-roledescription="carousel" aria-label="<?= esc(lang('Browse.slider.label'), 'attr') ?>">
        <div class="pms-hs-stage" data-slides data-bs-theme="dark">
            <?php for ($design = 1; $design <= $designs; $design++): ?>
                <?php $name = lang('Browse.slider.design', [$design, lang('Browse.slider.designs.' . $design)]) ?>
                <div class="pms-hs-slide pms-hd<?= $design ?><?= $design === 1 ? ' is-active' : '' ?>" data-slide data-name="<?= esc($name, 'attr') ?>"
                     role="group" aria-roledescription="slide" aria-label="<?= esc(lang('Browse.slider.of', [$design, $designs]), 'attr') ?>"<?= $design === 1 ? '' : ' inert' ?>>
                    <?= view('Modules\Browse\Views\slider\design' . $design, [
                        'slide'    => $demo,
                        'card'     => $card,
                        'facts'    => $facts,
                        'overview' => (string) $demo['overview'],
                        'tag'      => $design === 1 ? 'h1' : 'h2',
                        'first'    => $design === 1,
                        'picture'  => [
                            'picture' => $demo['backdrop'] ?? $card->poster,
                            'poster'  => $demo['backdrop'] === null && $card->poster !== null,
                            'tone'    => art_tone($card->name),
                            'first'   => $design === 1,
                        ],
                    ], ['saveData' => false]) ?>
                </div>
            <?php endfor ?>
        </div>
        <?php /* The script shows the bar: without it the first design stays, with nothing to press. */ ?>
        <div class="pms-hs-bar" data-slider-bar hidden>
            <button type="button" class="pms-hs-arrow pms-hs-prev" data-slider-step="-1" aria-label="<?= esc(lang('Browse.slider.previous'), 'attr') ?>"><?= icon('chevron') ?></button>
            <div class="pms-hs-dots">
                <?php for ($design = 1; $design <= $designs; $design++): ?>
                    <button type="button" class="pms-hs-dot" data-slide-to="<?= $design - 1 ?>"<?= $design === 1 ? ' aria-current="true"' : '' ?>
                            aria-label="<?= esc(lang('Browse.slider.design', [$design, lang('Browse.slider.designs.' . $design)]), 'attr') ?>"><?= sprintf('%02d', $design) ?></button>
                <?php endfor ?>
            </div>
            <button type="button" class="pms-hs-arrow pms-hs-next" data-slider-step="1" aria-label="<?= esc(lang('Browse.slider.next'), 'attr') ?>"><?= icon('chevron') ?></button>
            <p class="pms-hs-name" data-slider-name aria-live="polite"><?= esc(lang('Browse.slider.design', [1, lang('Browse.slider.designs.1')])) ?></p>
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
