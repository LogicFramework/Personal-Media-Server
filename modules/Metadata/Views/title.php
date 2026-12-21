<?php
/**
 * Correcting one movie or show. Variables: $item, $files (name by id), $match,
 * $query, $year, $results, $problem, $hasToken, $taken, $ratedByHand.
 */
$base    = '/admin/titles/' . $item->id;
$records = static fn (array $found): array => array_map(static fn (object $r): array => [
    'tmdb_id'       => $r->id,
    'name'          => $r->name,
    'original_name' => $r->originalName,
    'year'          => $r->year,
    'overview'      => $r->overview,
    'release_date'  => $r->releaseDate,
    'popularity'    => $r->popularity,
    'poster_path'   => $r->posterPath,
], $found);
$list = static fn (array $rows): string => view('Modules\Metadata\Views\candidates', ['records' => $rows, 'action' => $base . '/match', 'tmdbKind' => $item->kind === \Modules\Catalog\Services\TitleKind::Movie ? 'movie' : 'tv'], ['saveData' => false]);
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => 'review'], ['saveData' => false]) ?>
<a class="pms-back" href="/admin/review"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Catalog.correction.review')) ?></a>
<h1 class="h3 text-break" dir="auto"><?= esc($item->name) ?><?= $item->year === null ? '' : ' (' . $item->year . ')' ?></h1>
<p class="text-body-secondary">
    <span class="pms-tag"><?= esc(lang('Metadata.web.states.' . $item->metadataState->value)) ?></span>
    <?php if ($item->matchLocked): ?>
        <span class="pms-tag pms-tag-accent"><?= esc(lang('Metadata.web.byHand')) ?></span>
    <?php endif ?>
    <?php if ($item->tmdbId !== null): ?>
        <span><?= esc(lang('Metadata.web.number', [(string) $item->tmdbId])) ?></span>
    <?php endif ?>
    <?php if ($files !== []): ?>
        <a href="/titles/<?= $item->id ?>"><?= esc(lang('Metadata.web.view')) ?></a>
    <?php endif ?>
</p>

<?php if ($taken !== null): ?>
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Metadata.web.mergeTitle')) ?></h2>
        <p><?= esc(lang('Metadata.web.mergeHelp')) ?>
            <a href="/admin/titles/<?= $taken->id ?>/match" dir="auto"><?= esc($taken->name) ?><?= $taken->year === null ? '' : ' (' . $taken->year . ')' ?></a></p>
        <form method="post" action="<?= $base ?>/merge">
            <?= csrf_field() ?>
            <input type="hidden" name="into" value="<?= $taken->id ?>">
            <button class="btn btn-primary" type="submit"><?= esc(lang('Metadata.web.merge')) ?></button>
        </form>
    </section>
<?php endif ?>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Catalog.files')) ?></h2>
    <?php if ($files === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Metadata.web.noFiles')) ?></p>
    <?php endif ?>
    <ul class="list-unstyled mb-0">
        <?php foreach ($files as $id => $name): ?>
            <li><a class="text-break" dir="auto" href="/admin/files/<?= $id ?>"><?= esc($name) ?></a></li>
        <?php endforeach ?>
    </ul>
</section>

<?php if ($match !== null && $match['candidates'] !== []): ?>
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Metadata.web.suggested')) ?></h2>
        <?php if ($match['reason'] !== null): ?>
            <p class="small text-body-secondary"><?= esc(lang('Metadata.reasons.' . $match['reason'])) ?></p>
        <?php endif ?>
        <?= $list($match['candidates']) ?>
    </section>
<?php endif ?>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Metadata.web.search')) ?></h2>
    <?php if (! $hasToken): ?>
        <p class="text-body-secondary"><?= esc(lang('Metadata.cli.noToken')) ?></p>
    <?php else: ?>
        <form method="get" action="<?= $base ?>/match" class="row g-2 align-items-end mb-2">
            <div class="col-sm">
                <label class="form-label" for="q"><?= esc(lang('Catalog.correction.name')) ?></label>
                <input class="form-control" id="q" name="q" maxlength="200" required dir="auto" value="<?= esc($query, 'attr') ?>">
            </div>
            <div class="col-sm-3">
                <label class="form-label" for="year"><?= esc(lang('Catalog.correction.year')) ?></label>
                <input class="form-control" id="year" name="year" inputmode="numeric" maxlength="4" value="<?= esc($year, 'attr') ?>">
            </div>
            <div class="col-auto"><button class="btn btn-primary" type="submit"><?= esc(lang('Metadata.web.search')) ?></button></div>
        </form>
        <?php if ($problem !== null): ?>
            <p class="alert alert-warning" role="alert"><?= esc($problem) ?></p>
        <?php endif ?>
        <?php if ($results !== null): ?>
            <?php if ($results === []): ?>
                <p class="text-body-secondary"><?= esc(lang('Metadata.reasons.none')) ?></p>
            <?php endif ?>
            <?= $list($records($results)) ?>
        <?php endif ?>
    <?php endif ?>
    <form method="post" action="<?= $base ?>/match" class="row g-2 align-items-end mt-2">
        <?= csrf_field() ?>
        <div class="col-sm-4">
            <label class="form-label" for="tmdb_id"><?= esc(lang('Metadata.web.byNumber')) ?></label>
            <input class="form-control" id="tmdb_id" name="tmdb_id" inputmode="numeric" maxlength="10" required>
        </div>
        <div class="col-auto"><button class="btn btn-quiet" type="submit"><?= esc(lang('Metadata.web.use')) ?></button></div>
    </form>
</section>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Metadata.web.text')) ?></h2>
    <form method="post" action="<?= $base ?>/edit">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="name"><?= esc(lang('Catalog.correction.name')) ?></label>
            <input class="form-control" id="name" name="name" maxlength="500" required dir="auto"
                   value="<?= esc((string) (old('name', null, false) ?? $item->name), 'attr') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="overview"><?= esc(lang('Metadata.web.overview')) ?></label>
            <textarea class="form-control" id="overview" name="overview" rows="5" maxlength="4000" dir="auto"><?= esc((string) (old('overview', null, false) ?? $item->overview)) ?></textarea>
            <div class="form-text"><?= esc(lang('Metadata.web.textHelp')) ?></div>
        </div>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Catalog.correction.assign')) ?></button>
    </form>
</section>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Metadata.web.ratingTitle')) ?></h2>
    <p class="text-body-secondary">
        <?php if ($item->contentRating === null && $item->ratingAge === null): ?>
            <?= esc(lang('Metadata.web.ratingNone')) ?>
        <?php else: ?>
            <span class="pms-rating"><?= esc($item->contentRating ?? lang('Metadata.web.ratingAge', [(string) $item->ratingAge])) ?></span>
            <?= $item->ratingAge === null ? esc(lang('Metadata.web.ratingNoAge')) : esc(lang('Metadata.web.ratingFrom', [(string) $item->ratingAge])) ?>
        <?php endif ?>
        <?php if ($ratedByHand): ?>
            <span class="pms-tag pms-tag-accent"><?= esc(lang('Metadata.web.byHand')) ?></span>
        <?php endif ?>
    </p>
    <form method="post" action="<?= $base ?>/rating" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <div class="col-sm-5">
            <label class="form-label" for="content_rating"><?= esc(lang('Metadata.web.ratingLabel')) ?></label>
            <input class="form-control" id="content_rating" name="content_rating" maxlength="20" dir="auto" aria-describedby="rating-help"
                   value="<?= esc((string) (old('content_rating', null, false) ?? $item->contentRating), 'attr') ?>">
        </div>
        <div class="col-sm-3">
            <label class="form-label" for="rating_age"><?= esc(lang('Metadata.web.ratingAgeField')) ?></label>
            <input class="form-control" id="rating_age" name="rating_age" type="number" inputmode="numeric" min="0" max="18" aria-describedby="rating-help"
                   value="<?= esc((string) (old('rating_age', null, false) ?? $item->ratingAge), 'attr') ?>">
        </div>
        <div class="col-auto"><button class="btn btn-primary" type="submit"><?= esc(lang('Metadata.web.ratingSave')) ?></button></div>
        <div class="col-12 form-text mt-1" id="rating-help"><?= esc(lang('Metadata.web.ratingHelp')) ?></div>
    </form>
    <?php if ($ratedByHand): ?>
        <form method="post" action="<?= $base ?>/rating" class="mt-2">
            <?= csrf_field() ?>
            <input type="hidden" name="automatic" value="1">
            <button class="btn btn-quiet" type="submit"><?= esc(lang('Metadata.web.ratingAutomatic')) ?></button>
        </form>
    <?php endif ?>
</section>

<section class="pms-panel">
    <p class="small text-body-secondary"><?= esc(lang('Metadata.web.otherHelp')) ?></p>
    <div class="d-flex flex-wrap gap-2">
        <form method="post" action="<?= $base ?>/no-record">
            <?= csrf_field() ?>
            <button class="btn btn-quiet" type="submit"><?= esc(lang('Metadata.web.noRecord')) ?></button>
        </form>
        <form method="post" action="<?= $base ?>/automatic">
            <?= csrf_field() ?>
            <button class="btn btn-quiet" type="submit"><?= esc(lang('Metadata.web.automatic')) ?></button>
        </form>
    </div>
</section>
<?= $this->endSection() ?>
