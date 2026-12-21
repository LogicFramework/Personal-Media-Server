<?php
/** A title of the wanted or hidden list. Variables: $item, $actions, $from, $note (a line under the name, or null). */
?>
<li class="list-group-item d-flex flex-wrap align-items-center gap-3">
    <span class="pms-art pms-listed-art pms-art-<?= art_tone($item['name']) ?>">
        <?php if ($item['poster'] !== null): ?>
            <img src="<?= esc($item['poster'], 'attr') ?>" alt="" loading="lazy" decoding="async">
        <?php endif ?>
    </span>
    <span class="me-auto min-w-0">
        <span class="d-block text-break" dir="auto"><?= esc($item['name']) ?><?= $item['year'] === null ? '' : ' (' . (int) $item['year'] . ')' ?></span>
        <span class="d-flex flex-wrap gap-2 small">
            <?php if ($note !== null): ?><span class="text-body-secondary"><?= esc($note) ?></span><?php endif ?>
            <a target="_blank" rel="noopener noreferrer" href="<?= esc($item['tmdb']) ?>"><?= esc(lang('Discovery.tmdb')) ?></a>
            <?php if ($item['imdb'] !== null): ?>
                <a target="_blank" rel="noopener noreferrer" href="<?= esc($item['imdb']) ?>"><?= esc(lang('Discovery.imdb')) ?></a>
            <?php endif ?>
        </span>
    </span>
    <?= view('Modules\Discovery\Views\buttons', ['kind' => $item['kind'], 'tmdbId' => $item['tmdbId'], 'name' => $item['name'], 'actions' => $actions, 'from' => $from], ['saveData' => false]) ?>
</li>
