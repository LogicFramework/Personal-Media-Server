<?php /** The shows a profile follows. Variables: $views (list of FollowView). */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3"><?= esc(lang('Sources.following.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Sources.following.help')) ?></p>

<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('Sources.following.add')) ?></h2>
    <form method="post" action="/following" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <div class="col-12 col-md">
            <label class="form-label" for="name"><?= esc(lang('Sources.following.name')) ?></label>
            <input class="form-control" id="name" name="name" maxlength="200" required dir="auto">
        </div>
        <div class="col-auto">
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" id="specials" name="specials" value="1">
                <label class="form-check-label" for="specials"><?= esc(lang('Sources.following.specials')) ?></label>
            </div>
        </div>
        <div class="col-auto"><button class="btn btn-primary" type="submit"><?= esc(lang('Sources.following.follow')) ?></button></div>
    </form>
</section>

<?php if ($views === []): ?>
    <p class="pms-panel text-center"><?= esc(lang('Sources.following.empty')) ?></p>
<?php endif ?>
<ul class="list-group">
    <?php foreach ($views as $view): ?>
        <li class="list-group-item">
            <a class="d-block text-break fw-semibold" dir="auto" href="/following/<?= $view->seriesId ?>"><?= esc($view->name) ?></a>
            <span class="d-flex flex-wrap column-gap-3 small text-body-secondary">
                <span><?= $view->next === null ? esc(lang('Sources.following.nothingNext')) : esc(lang('Sources.following.next', [$view->next->code()])) ?></span>
                <?php if ($view->newSinceLastWatched !== []): ?><span><?= esc(lang('Sources.following.newCount', [count($view->newSinceLastWatched)])) ?></span><?php endif ?>
                <?php if ($view->gaps !== []): ?><span><?= esc(lang('Sources.following.gapCount', [count($view->gaps)])) ?></span><?php endif ?>
            </span>
        </li>
    <?php endforeach ?>
</ul>
<?= $this->endSection() ?>
