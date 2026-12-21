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
    <?php $many = count($slides) > 1 ?>
    <section id="home-slider" class="pms-slider" data-pms-slider aria-roledescription="carousel" aria-label="<?= esc(lang('Browse.slider.label'), 'attr') ?>">
        <div class="pms-slides" data-slides>
            <?php foreach ($slides as $index => $slide): ?>
                <?php $card = $slide['card'] ?>
                <?php $heading = $index === 0 ? 'h1' : 'h2' ?>
                <?php $tone = 'pms-art-' . art_tone($card->name) ?>
                <?php /* The slide has the shape of the backdrop, 16:9, so the whole picture is in it. */ ?>
                <div class="pms-slide<?= $slide['backdrop'] === null ? ' pms-slide-plain ' . $tone : '' ?><?= $index === 0 ? ' is-active' : '' ?>" data-slide role="group" aria-roledescription="slide" aria-label="<?= esc(lang('Browse.slider.of', [$index + 1, count($slides)]), 'attr') ?>"<?= $index === 0 ? '' : ' inert' ?>>
                    <?php if ($slide['backdrop'] !== null): ?>
                        <span class="pms-slide-media <?= $tone ?>" aria-hidden="true">
                            <img src="<?= esc($slide['backdrop'], 'attr') ?>" alt=""<?= $index === 0 ? '' : ' loading="lazy"' ?> decoding="async">
                        </span>
                    <?php elseif ($card->poster !== null): ?>
                        <span class="pms-art pms-poster pms-slide-poster"><img src="<?= esc($card->poster, 'attr') ?>" alt=""></span>
                    <?php endif ?>
                    <div class="pms-slide-text">
                        <<?= $heading ?><?= $index === 0 ? ' id="featured"' : '' ?> class="text-break" dir="auto"><?= esc($card->name) ?></<?= $heading ?>>
                        <p class="pms-slide-facts">
                            <?= esc(implode(' · ', array_filter([
                                (string) $card->episode,
                                (string) $card->year,
                                $card->minutesLeft === null ? '' : lang('Browse.minutesLeft', [$card->minutesLeft]),
                            ]))) ?>
                        </p>
                        <?php if ($slide['overview'] !== null && $slide['overview'] !== ''): ?>
                            <p class="pms-clamp pms-slide-overview" dir="auto"><?= esc($slide['overview']) ?></p>
                        <?php endif ?>
                        <div class="d-flex flex-wrap gap-2">
                            <?php if ($slide['playFileId'] !== null): ?>
                                <a class="btn btn-primary" href="/play/<?= $slide['playFileId'] ?>">
                                    <?= icon('play') ?><?= esc(lang($card->percent === null ? 'Browse.play' : 'Browse.resume')) ?>
                                </a>
                            <?php endif ?>
                            <a class="btn btn-quiet" href="<?= esc($card->url) ?>"><?= esc(lang('Browse.details')) ?></a>
                        </div>
                    </div>
                </div>
            <?php endforeach ?>
        </div>
        <?php if ($many): ?>
            <?php /* The script shows these: without it the first title stays, with nothing to press. */ ?>
            <button type="button" class="pms-slider-arrow pms-slider-prev" data-slider-step="-1" hidden aria-label="<?= esc(lang('Browse.slider.previous'), 'attr') ?>"><?= icon('chevron') ?></button>
            <button type="button" class="pms-slider-arrow pms-slider-next" data-slider-step="1" hidden aria-label="<?= esc(lang('Browse.slider.next'), 'attr') ?>"><?= icon('chevron') ?></button>
            <div class="pms-slider-tabs" data-slider-tabs hidden>
                <?php foreach ($slides as $index => $slide): ?>
                    <button type="button" class="pms-slider-tab<?= $index === 0 ? ' is-active' : '' ?>" data-slide-to="<?= $index ?>"<?= $index === 0 ? ' aria-current="true"' : '' ?>>
                        <span class="pms-slider-bar" aria-hidden="true"><span></span></span>
                        <span class="visually-hidden"><?= esc(lang('Browse.slider.goTo', [$index + 1])) ?>:</span>
                        <span class="pms-slider-name" dir="auto"><?= esc($slide['card']->name) ?></span>
                    </button>
                <?php endforeach ?>
                <button type="button" class="btn btn-sm btn-quiet pms-slider-toggle" data-slider-toggle aria-pressed="false"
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
