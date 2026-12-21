<?php
/** One file and what it is. Variables: $file (FileDetail), $played. */
$parsed = $file->parsed;
$first  = $played[0] ?? null;
// A mixed library has no kind of its own: the file is what it was read as, or what it is linked to.
$shows  = match ($file->libraryKind->value) {
    'shows' => true,
    'mixed' => ($first['show'] ?? null) !== null || $parsed?->kind === \Modules\Library\Recognition\ParsedKind::Episode,
    default => false,
};
$owner  = $first === null ? null : ($first['show'] ?? $first['title']);
$typed  = static fn (string $field, int|string|null $value): string => esc((string) (old($field, null, false) ?? $value ?? ''), 'attr');
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => 'review'], ['saveData' => false]) ?>
<a class="pms-back" href="/admin/files"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Catalog.correction.files')) ?></a>
<h1 class="h3 text-break" dir="ltr"><?= esc($file->relativePath) ?></h1>
<p class="text-body-secondary">
    <span dir="auto"><?= esc($file->libraryName) ?></span> ·
    <span class="text-break" dir="ltr"><?= esc($file->folder) ?></span> ·
    <span class="pms-tag"><?= esc(lang('Catalog.correction.states.' . $file->state->value)) ?></span>
</p>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Catalog.correction.playedBy')) ?></h2>
    <?php if ($played === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Catalog.correction.nothing')) ?></p>
    <?php endif ?>
    <ul class="list-unstyled mb-0">
        <?php foreach ($played as ['title' => $title, 'show' => $show]): ?>
            <li>
                <a href="/admin/titles/<?= ($show ?? $title)->id ?>/match" dir="auto"><?= esc(($show ?? $title)->name) ?></a>
                <?php if ($show !== null): ?>
                    · <?= esc(lang('Catalog.season', [$title->seasonNumber])) ?>, <?= esc(lang('Catalog.episode', [$title->episodeNumber])) ?>
                <?php elseif ($title->year !== null): ?>
                    (<?= $title->year ?>)
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
</section>

<?php if ($file->nfo !== null || $file->showNfo !== null): ?>
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Catalog.correction.nfo.heading')) ?></h2>
        <p class="small text-body-secondary"><?= esc(lang('Catalog.correction.nfo.help')) ?></p>
        <dl class="mb-0">
            <?php foreach (['own' => $file->nfo, 'show' => $file->showNfo] as $role => $nfo): ?>
                <?php if ($nfo === null) {
                    continue;
                } ?>
                <dt><?= esc(lang('Catalog.correction.nfo.' . $role)) ?></dt>
                <dd>
                    <span class="text-break" dir="ltr"><?= esc($nfo->relativePath) ?></span>
                    <?php if ($nfo->info === null): ?>
                        <div class="text-body-secondary"><?= esc(lang('Catalog.correction.nfo.problems.' . $nfo->problem)) ?></div>
                    <?php else: ?>
                        <?php $info = $nfo->info ?>
                        · <span class="pms-tag"><?= esc(lang('Catalog.correction.nfo.kinds.' . $info->kind->value)) ?></span>
                        <?php $ids = array_filter(['TMDB' => $info->tmdbId, 'IMDb' => $info->imdbId, 'TVDB' => $info->tvdbId], static fn ($id): bool => $id !== null) ?>
                        <div>
                            <?= esc(lang('Catalog.correction.nfo.ids')) ?>:
                            <?php if ($ids === []): ?>
                                <?= esc(lang('Catalog.correction.nfo.noIds')) ?>
                            <?php else: ?>
                                <span dir="ltr"><?= esc(implode(' · ', array_map(static fn (string $source, int|string $id): string => $source . ' ' . $id, array_keys($ids), $ids))) ?></span>
                            <?php endif ?>
                        </div>
                        <?php if ($info->title !== null): ?>
                            <div><?= esc(lang('Catalog.correction.nfo.title')) ?>: <span dir="auto"><?= esc($info->title) ?></span><?= $info->year === null ? '' : ' (' . $info->year . ')' ?></div>
                        <?php endif ?>
                        <?php if ($info->episodes !== []): ?>
                            <div><?= esc(lang('Catalog.correction.nfo.episodes')) ?>:
                                <span dir="ltr"><?= esc(implode(', ', array_map(static fn (\Modules\Library\Nfo\NfoEpisode $e): string => 'S' . ($e->season ?? '?') . 'E' . ($e->episode ?? '?'), $info->episodes))) ?></span>
                            </div>
                        <?php endif ?>
                    <?php endif ?>
                </dd>
            <?php endforeach ?>
        </dl>
    </section>
<?php endif ?>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang($shows ? 'Catalog.correction.isEpisode' : 'Catalog.correction.isMovie')) ?></h2>
    <form method="post" action="/admin/files/<?= $file->id ?>/<?= $shows ? 'episodes' : 'movie' ?>">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="name"><?= esc(lang($shows ? 'Catalog.correction.showName' : 'Catalog.correction.name')) ?></label>
            <input class="form-control" id="name" name="name" maxlength="500" required dir="auto"
                   value="<?= $typed('name', $owner?->name ?? $parsed?->title) ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="year"><?= esc(lang('Catalog.correction.year')) ?></label>
            <input class="form-control" id="year" name="year" inputmode="numeric" maxlength="4"
                   value="<?= $typed('year', $owner?->year ?? $parsed?->year) ?>">
        </div>
        <?php if ($shows): ?>
            <div class="mb-3">
                <label class="form-label" for="season"><?= esc(lang('Catalog.correction.season')) ?></label>
                <input class="form-control" id="season" name="season" inputmode="numeric" maxlength="6" required
                       value="<?= $typed('season', $first['title']->seasonNumber ?? $parsed?->season) ?>">
            </div>
            <div class="mb-3">
                <label class="form-label" for="episodes"><?= esc(lang('Catalog.correction.episodes')) ?></label>
                <input class="form-control" id="episodes" name="episodes" maxlength="200" required aria-describedby="episodes-help"
                       value="<?= $typed('episodes', implode(', ', $played === [] ? ($parsed?->episodes ?? []) : array_map(static fn (array $p): int => (int) $p['title']->episodeNumber, $played))) ?>">
                <div class="form-text" id="episodes-help"><?= esc(lang('Catalog.correction.episodesHelp')) ?></div>
            </div>
        <?php else: ?>
            <div class="mb-3">
                <label class="form-label" for="part"><?= esc(lang('Catalog.correction.part')) ?></label>
                <input class="form-control" id="part" name="part" inputmode="numeric" maxlength="3"
                       value="<?= $typed('part', $parsed?->part ?? 1) ?>">
            </div>
        <?php endif ?>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Catalog.correction.assign')) ?></button>
    </form>
</section>

<section class="pms-panel">
    <p class="small text-body-secondary"><?= esc(lang('Catalog.correction.fileHelp')) ?></p>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($file->state->value !== 'ignored'): ?>
            <form method="post" action="/admin/files/<?= $file->id ?>/ignore">
                <?= csrf_field() ?>
                <button class="btn btn-quiet" type="submit"><?= esc(lang('Catalog.correction.ignore')) ?></button>
            </form>
        <?php endif ?>
        <form method="post" action="/admin/files/<?= $file->id ?>/recognize">
            <?= csrf_field() ?>
            <button class="btn btn-quiet" type="submit"><?= esc(lang('Catalog.correction.recognizeAgain')) ?></button>
        </form>
    </div>
</section>
<?= $this->endSection() ?>
