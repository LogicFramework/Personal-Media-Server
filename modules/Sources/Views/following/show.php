<?php /** One followed show. Variables: $view (FollowView). */
$badge = ['available' => 'success', 'newly_published' => 'info', 'missing' => 'warning', 'upcoming' => 'secondary'];
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<a class="pms-back" href="/following"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Sources.following.title')) ?></a>
<h1 class="h3 text-break" dir="auto"><?= esc($view->name) ?></h1>

<p class="d-flex flex-wrap gap-3 align-items-center">
    <span><?= $view->next === null ? esc(lang('Sources.following.nothingNext')) : esc(lang('Sources.following.next', [$view->next->code()])) ?></span>
    <form method="post" action="/following/<?= $view->seriesId ?>/unfollow" class="d-inline"><?= csrf_field() ?>
        <button class="btn btn-sm btn-outline-secondary" type="submit"><?= esc(lang('Sources.following.unfollow')) ?></button>
    </form>
</p>

<?php foreach (['newSinceLastWatched' => 'Sources.following.newTitle', 'gaps' => 'Sources.following.gapTitle'] as $property => $label): ?>
    <?php if ($view->{$property} !== []): ?>
        <section class="pms-panel mb-3">
            <h2 class="h5"><?= esc(lang($label)) ?></h2>
            <p class="mb-0"><?= esc(implode(', ', array_map(static fn (\Modules\Sources\Tracking\EpisodeLine $l): string => $l->code(), $view->{$property}))) ?></p>
        </section>
    <?php endif ?>
<?php endforeach ?>

<section class="pms-panel">
    <h2 class="h5"><?= esc(lang('Sources.following.episodes')) ?></h2>
    <?php if ($view->episodes === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Sources.following.noEpisodes')) ?></p>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($view->episodes as $line): ?>
                <li class="list-group-item bg-transparent px-0 d-flex flex-wrap align-items-center gap-2">
                    <?php if ($line->titleId !== null && $line->status === 'available'): ?>
                        <a href="/titles/<?= $line->titleId ?>"><?= esc($line->code()) ?></a>
                    <?php elseif ($line->pageUrl !== null): ?>
                        <a href="/following/<?= $view->seriesId ?>/watch/<?= $line->season ?>/<?= $line->episode ?>"><?= esc($line->code()) ?></a>
                        <span class="small text-body-secondary"><?= esc(lang('Sources.following.watchOnSite')) ?></span>
                    <?php else: ?>
                        <span><?= esc($line->code()) ?></span>
                    <?php endif ?>
                    <span class="badge text-bg-<?= $badge[$line->status] ?>"><?= esc(lang('Sources.episode.' . $line->status)) ?></span>
                    <?php if ($line->watch !== 'unwatched'): ?><span class="small text-body-secondary"><?= esc(lang('Sources.watch.' . $line->watch)) ?></span><?php endif ?>
                    <?php if ($line->date !== null): ?><time class="small text-body-secondary" datetime="<?= $line->date->format('Y-m-d') ?>"><?= $line->date->format('Y-m-d') ?></time><?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
    <form method="post" action="/following/<?= $view->seriesId ?>/specials" class="mt-3 d-flex flex-wrap gap-2"><?= csrf_field() ?>
        <button class="btn btn-sm btn-outline-secondary" type="submit" name="specials" value="1"><?= esc(lang('Sources.following.specials')) ?></button>
        <button class="btn btn-sm btn-outline-secondary" type="submit" name="specials" value="0"><?= esc(lang('Sources.following.noSpecials')) ?></button>
    </form>
</section>
<?= $this->endSection() ?>
