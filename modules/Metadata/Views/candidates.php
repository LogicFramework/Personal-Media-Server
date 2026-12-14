<?php
/**
 * Records to choose from. Variables: $records (tmdb_id, name, original_name, year, overview and,
 * when known, release_date, popularity, poster_path), $action, $tmdbKind ('movie' or 'tv').
 */
?>
<ul class="list-group list-group-flush">
    <?php foreach ($records as $record): ?>
        <?php
        $poster  = isset($record['poster_path']) && is_string($record['poster_path']) ? ltrim($record['poster_path'], '/') : null;
        $facts   = array_filter([
            ! empty($record['release_date']) ? lang('Metadata.web.released', [(string) $record['release_date']]) : null,
            isset($record['popularity']) ? lang('Metadata.web.popularity', [number_format((float) $record['popularity'], 1, '.', '')]) : null,
            lang('Metadata.web.number', [(string) (int) $record['tmdb_id']]),
        ]);
        ?>
        <li class="list-group-item bg-transparent px-0 pms-candidate">
            <?php if ($poster !== null): ?>
                <img class="pms-candidate-poster" src="/admin/tmdb-poster/<?= esc($poster, 'url') ?>" width="92" height="138" loading="lazy" alt="<?= esc((string) $record['name'], 'attr') ?>">
            <?php else: ?>
                <span class="pms-candidate-poster pms-candidate-none small text-body-secondary"><?= esc(lang('Metadata.web.noPoster')) ?></span>
            <?php endif ?>
            <div class="pms-candidate-text">
                <strong class="d-block text-break" dir="auto"><?= esc((string) $record['name']) ?><?= $record['year'] === null ? '' : ' (' . (int) $record['year'] . ')' ?></strong>
                <?php if ($record['original_name'] !== null && $record['original_name'] !== $record['name']): ?>
                    <span class="d-block small text-break" dir="auto"><?= esc($record['original_name']) ?></span>
                <?php endif ?>
                <span class="d-block small text-body-secondary"><?= esc(implode(' · ', $facts)) ?></span>
                <?php if ($record['overview'] !== null && $record['overview'] !== ''): ?>
                    <span class="d-block small text-body-secondary text-break mt-1" dir="auto"><?= esc(mb_strimwidth($record['overview'], 0, 600, '…')) ?></span>
                <?php endif ?>
                <form method="post" action="<?= esc($action, 'attr') ?>" class="d-flex flex-wrap align-items-center gap-2 mt-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="tmdb_id" value="<?= (int) $record['tmdb_id'] ?>">
                    <button class="btn btn-sm btn-primary" type="submit"><?= esc(lang('Metadata.web.use')) ?></button>
                    <a class="small" href="<?= esc('https://www.themoviedb.org/' . ($tmdbKind ?? 'movie') . '/' . (int) $record['tmdb_id'], 'attr') ?>" target="_blank" rel="noopener noreferrer"><?= esc(lang('Metadata.web.openTmdb')) ?></a>
                </form>
            </div>
        </li>
    <?php endforeach ?>
</ul>
