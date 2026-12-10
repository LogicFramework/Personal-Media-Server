<?php /** What a title is about. Variables: $item, $genres, $directors, $actors, $correct, $rescan, $refresh. */ ?>
<?php if ($item->overview !== null && $item->overview !== ''): ?>
    <h2 class="pms-section-title"><?= esc(lang('Browse.title.overview')) ?></h2>
    <p class="text-break" dir="auto"><?= esc($item->overview) ?></p>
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
                <span class="pms-initial pms-art-<?= $index % 8 + 1 ?>" aria-hidden="true"><?= esc(mb_substr($person['name'], 0, 1)) ?></span>
                <span class="pms-title-text">
                    <a class="d-block text-break" dir="auto" href="/search?<?= esc(http_build_query(['q' => $person['name']])) ?>"><?= esc($person['name']) ?></a>
                    <?php if ($person['character'] !== null && $person['character'] !== ''): ?>
                        <span class="d-block small text-body-secondary text-break" dir="auto"><?= esc($person['character']) ?></span>
                    <?php endif ?>
                </span>
            </li>
        <?php endforeach ?>
    </ul>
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
