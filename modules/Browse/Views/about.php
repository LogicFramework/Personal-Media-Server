<?php
/**
 * What a title is about. Variables: $item, $genres, $directors, $actors, $correct, $rescan, $refresh and,
 * optionally, $extras (TitleFacts::extrasOf()) and $similar (cards of recommended titles on this server).
 */
$extras ??= [];
$similar ??= [];
$overview = $extras['overview'] ?? $item->overview;
$spoken   = ($extras['originalLanguage'] ?? null) === null ? null : Locale::getDisplayLanguage($extras['originalLanguage'], service('language')->getLocale());
$country  = ($extras['originCountry'] ?? null) === null ? null : Locale::getDisplayRegion('-' . $extras['originCountry'], service('language')->getLocale());
$made     = array_filter([$country, $spoken === null || $spoken === ($extras['originalLanguage'] ?? '') ? null : lang('Browse.title.spokenIn', [$spoken])]);
?>
<?php if ($overview !== null && $overview !== ''): ?>
    <h2 class="pms-section-title"><?= esc(lang('Browse.title.overview')) ?></h2>
    <p class="text-break" dir="auto"><?= esc($overview) ?></p>
<?php endif ?>
<?php if (($extras['trailerKey'] ?? null) !== null || ($extras['imdbId'] ?? null) !== null): ?>
    <?php // Links only: nothing of another site is loaded into this page. ?>
    <p class="d-flex flex-wrap gap-2">
        <?php if (($extras['trailerKey'] ?? null) !== null): ?>
            <a class="btn btn-sm btn-quiet" target="_blank" rel="noopener noreferrer"
               href="<?= esc('https://www.youtube.com/watch?v=' . $extras['trailerKey']) ?>"><?= icon('play') ?><?= esc(lang('Browse.title.trailer')) ?></a>
        <?php endif ?>
        <?php if (($extras['imdbId'] ?? null) !== null): ?>
            <a class="btn btn-sm btn-quiet" target="_blank" rel="noopener noreferrer"
               href="<?= esc('https://www.imdb.com/title/' . $extras['imdbId'] . '/') ?>"><?= esc(lang('Browse.title.imdb')) ?></a>
        <?php endif ?>
    </p>
<?php endif ?>
<?php if ($made !== []): ?>
    <p><span class="text-body-secondary"><?= esc(lang('Browse.title.madeIn')) ?></span> <?= esc(implode(' · ', $made)) ?></p>
<?php endif ?>
<?php if ($genres !== []): ?>
    <ul class="list-unstyled d-flex flex-wrap gap-2" aria-label="<?= esc(lang('Browse.title.genres'), 'attr') ?>">
        <?php foreach ($genres as $genre): ?>
            <li class="pms-tag" dir="auto"><?= esc($genre) ?></li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
<?php if ($directors !== []): ?>
    <p><span class="text-body-secondary"><?= esc(lang('Browse.title.directors')) ?></span> <span dir="auto"><?= esc(implode(', ', $directors)) ?></span></p>
<?php endif ?>
<?php if ($actors !== []): ?>
    <h2 class="pms-section-title"><?= esc(lang('Browse.title.cast')) ?></h2>
    <ul class="pms-cast-list list-unstyled">
        <?php foreach ($actors as $index => $person): ?>
            <li class="d-flex align-items-center gap-2">
                <?php if (($person['photo'] ?? null) !== null): ?>
                    <img class="pms-initial pms-portrait" src="<?= esc($person['photo'], 'attr') ?>" alt="" loading="lazy" decoding="async">
                <?php else: ?>
                    <span class="pms-initial pms-art-<?= $index % 8 + 1 ?>" aria-hidden="true"><?= esc(mb_substr($person['name'], 0, 1)) ?></span>
                <?php endif ?>
                <span class="pms-title-text">
                    <a class="d-block text-break" dir="auto" href="/people/<?= (int) $person['id'] ?>"><?= esc($person['name']) ?></a>
                    <?php if ($person['character'] !== null && $person['character'] !== ''): ?>
                        <span class="d-block small text-body-secondary text-break" dir="auto"><?= esc($person['character']) ?></span>
                    <?php endif ?>
                </span>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
<?php if (($lists ?? null) !== null): ?>
    <?php $absent = array_values(array_filter($lists['own'], static fn (array $l): bool => ! in_array($l['id'], $lists['holding'], true))) ?>
    <section class="mb-3" aria-labelledby="title-lists">
        <h2 class="pms-section-title" id="title-lists"><?= esc(lang('Browse.lists.onLists')) ?></h2>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php foreach ($lists['own'] as $list): ?>
                <?php if (in_array($list['id'], $lists['holding'], true)): ?>
                    <form method="post" action="/lists/<?= $list['id'] ?>/items/<?= $item->id ?>/delete">
                        <?= csrf_field() ?>
                        <input type="hidden" name="from" value="/titles/<?= $item->id ?>">
                        <span class="pms-tag d-inline-flex align-items-center gap-1">
                            <a href="/lists/<?= $list['id'] ?>" dir="auto"><?= esc($list['name']) ?></a>
                            <button type="submit" class="btn btn-sm btn-link p-0 lh-1" aria-label="<?= esc(lang('Browse.lists.removeFrom', [$list['name']]), 'attr') ?>"><?= icon('close') ?></button>
                        </span>
                    </form>
                <?php endif ?>
            <?php endforeach ?>
            <?php if ($absent !== []): ?>
                <form class="d-flex gap-2" method="post" action="/lists/items">
                    <?= csrf_field() ?>
                    <input type="hidden" name="title_id" value="<?= $item->id ?>">
                    <input type="hidden" name="from" value="/titles/<?= $item->id ?>">
                    <label class="visually-hidden" for="add-to-list"><?= esc(lang('Browse.lists.addTo')) ?></label>
                    <select class="form-select form-select-sm" id="add-to-list" name="list_id">
                        <?php foreach ($absent as $list): ?>
                            <option value="<?= $list['id'] ?>" dir="auto"><?= esc($list['name']) ?></option>
                        <?php endforeach ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-quiet text-nowrap"><?= icon('plus') ?><?= esc(lang('Browse.lists.add')) ?></button>
                </form>
            <?php endif ?>
            <form class="d-flex gap-2" method="post" action="/lists">
                <?= csrf_field() ?>
                <input type="hidden" name="title_id" value="<?= $item->id ?>">
                <input type="hidden" name="from" value="/titles/<?= $item->id ?>">
                <label class="visually-hidden" for="new-list"><?= esc(lang('Browse.lists.name')) ?></label>
                <input class="form-control form-control-sm" id="new-list" name="name" type="text" maxlength="100" required dir="auto" autocomplete="off"
                       placeholder="<?= esc(lang('Browse.lists.newWithThis'), 'attr') ?>">
                <button type="submit" class="btn btn-sm btn-quiet text-nowrap"><?= icon('plus') ?><?= esc(lang('Browse.lists.create')) ?></button>
            </form>
        </div>
    </section>
<?php endif ?>
<?php if ($similar !== []): ?>
    <?= view('Modules\Browse\Views\row', ['heading' => lang('Browse.title.similar'), 'cards' => $similar, 'id' => 'similar-heading', 'quick' => false, 'links' => []], ['saveData' => false]) ?>
<?php endif ?>
<?php if ($correct): ?>
    <p class="mt-3 mb-0"><a href="/admin/titles/<?= $item->id ?>/match"><?= esc(lang('Catalog.correction.open')) ?></a></p>
<?php endif ?>
<?php if ($rescan || $refresh): ?>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <?php foreach (['rescan' => [$rescan, 'folder'], 'refresh' => [$refresh, 'search']] as $action => [$allowed, $symbol]): ?>
            <?php if ($allowed): ?>
                <form method="post" action="/titles/<?= $item->id ?>/<?= $action ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm btn-quiet"><?= icon($symbol) ?><?= esc(lang('Browse.title.' . $action)) ?></button>
                </form>
            <?php endif ?>
        <?php endforeach ?>
    </div>
<?php endif ?>
