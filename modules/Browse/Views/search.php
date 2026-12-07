<?php /** Variables: $text, $found (null while the text is too short). */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3 mb-3"><?= esc(lang('App.nav.search')) ?></h1>
<form method="get" action="/search" data-live-search role="search" class="d-flex flex-wrap gap-2 mb-3">
    <label class="visually-hidden" for="q"><?= esc(lang('Browse.search.label')) ?></label>
    <input class="form-control pms-search" type="search" id="q" name="q" maxlength="100" autocomplete="off" autofocus
           placeholder="<?= esc(lang('Browse.search.label'), 'attr') ?>" value="<?= esc($text, 'attr') ?>">
    <button class="btn btn-primary" type="submit"><?= icon('search') ?><?= esc(lang('Browse.search.submit')) ?></button>
</form>
<p class="visually-hidden" role="status" data-live-status></p>

<div id="results">
    <?php if ($found === null): ?>
        <p class="text-body-secondary" data-live-count><?= esc(lang('Browse.search.hint')) ?></p>
    <?php else: ?>
        <?php $total = count($found['collections']) + count($found['movies']) + count($found['shows']) + count($found['episodes']) + count($found['people']) ?>
        <?php if ($total === 0): ?>
            <p class="pms-panel text-center text-break" data-live-count><?= esc(lang('Browse.search.nothing', [$text])) ?></p>
        <?php else: ?>
            <p class="visually-hidden" data-live-count><?= esc(lang('Catalog.count', [$total])) ?></p>
        <?php endif ?>
        <?php if ($found['collections'] !== []): ?>
            <section aria-labelledby="found-collections">
                <h2 class="pms-section-title" id="found-collections"><?= esc(lang('Browse.search.collections')) ?></h2>
                <div class="pms-grid">
                    <?php foreach ($found['collections'] as $card): ?>
                        <?= view('Modules\Browse\Views\collection-card', ['card' => $card], ['saveData' => false]) ?>
                    <?php endforeach ?>
                </div>
            </section>
        <?php endif ?>
        <?php foreach (['movies', 'shows'] as $group): ?>
            <?php if ($found[$group] !== []): ?>
                <section aria-labelledby="found-<?= $group ?>">
                    <h2 class="pms-section-title" id="found-<?= $group ?>"><?= esc(lang('Browse.search.' . $group)) ?></h2>
                    <div class="pms-grid">
                        <?php foreach ($found[$group] as $card): ?>
                            <?= view('Modules\Browse\Views\card', ['card' => $card, 'quick' => false], ['saveData' => false]) ?>
                        <?php endforeach ?>
                    </div>
                </section>
            <?php endif ?>
        <?php endforeach ?>
        <?php if ($found['episodes'] !== []): ?>
            <section aria-labelledby="found-episodes">
                <h2 class="pms-section-title" id="found-episodes"><?= esc(lang('Browse.search.episodes')) ?></h2>
                <ul class="list-group">
                    <?php foreach ($found['episodes'] as ['episode' => $episode, 'show' => $show]): ?>
                        <li class="list-group-item">
                            <a class="d-block text-break" dir="auto" href="/titles/<?= $show->id ?>?season=<?= (int) $episode->seasonNumber ?>#episode-<?= $episode->id ?>"><?= esc($episode->name) ?></a>
                            <span class="small text-body-secondary" dir="auto"><?= esc($show->name . ' · ' . lang('Browse.code', [(int) $episode->seasonNumber, (int) $episode->episodeNumber])) ?></span>
                        </li>
                    <?php endforeach ?>
                </ul>
            </section>
        <?php endif ?>
        <?php if ($found['people'] !== []): ?>
            <section aria-labelledby="found-people">
                <h2 class="pms-section-title" id="found-people"><?= esc(lang('Browse.search.people')) ?></h2>
                <ul class="list-group">
                    <?php foreach ($found['people'] as $person): ?>
                        <li class="list-group-item">
                            <h3 class="h6 mb-1 text-break" dir="auto"><?= esc($person['name']) ?></h3>
                            <ul class="list-unstyled d-flex flex-wrap column-gap-3 mb-0">
                                <?php foreach ($person['titles'] as $item): ?>
                                    <li><a class="d-inline-block py-1 text-break" dir="auto" href="/titles/<?= $item->id ?>"><?= esc(trim($item->name . ' ' . ($item->releaseYear() === null ? '' : '(' . $item->releaseYear() . ')'))) ?></a></li>
                                <?php endforeach ?>
                            </ul>
                        </li>
                    <?php endforeach ?>
                </ul>
            </section>
        <?php endif ?>
    <?php endif ?>
</div>
<?= $this->endSection() ?>
