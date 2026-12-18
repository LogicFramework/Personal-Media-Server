<?php
/** /lists. Variables: $lists (ListService::customLists()). */
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3"><?= esc(lang('Browse.lists.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Browse.lists.intro')) ?></p>

<form class="d-flex flex-wrap gap-2 mb-4" method="post" action="/lists">
    <?= csrf_field() ?>
    <label class="visually-hidden" for="list-name"><?= esc(lang('Browse.lists.name')) ?></label>
    <input class="form-control pms-list-name" id="list-name" name="name" type="text" maxlength="100" required dir="auto"
           autocomplete="off" placeholder="<?= esc(lang('Browse.lists.namePlaceholder'), 'attr') ?>">
    <button type="submit" class="btn btn-primary"><?= icon('plus') ?><?= esc(lang('Browse.lists.create')) ?></button>
</form>

<section aria-labelledby="own-lists">
    <h2 class="pms-section-title" id="own-lists"><?= esc(lang('Browse.lists.own')) ?></h2>
    <?php if ($lists['own'] === []): ?>
        <p class="text-body-secondary"><?= esc(lang('Browse.lists.noneOwn')) ?></p>
    <?php else: ?>
        <ul class="list-group mb-4">
            <?php foreach ($lists['own'] as $list): ?>
                <li class="list-group-item d-flex flex-wrap align-items-center column-gap-3">
                    <a class="text-break" dir="auto" href="/lists/<?= $list['id'] ?>"><?= esc($list['name']) ?></a>
                    <span class="small text-body-secondary"><?= esc(lang('Browse.lists.count', [$list['count']])) ?></span>
                    <?php if ($list['sharedWith'] !== []): ?>
                        <span class="pms-tag ms-auto"><?= esc(lang('Browse.lists.sharedCount', [count($list['sharedWith'])])) ?></span>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>

<?php if ($lists['shared'] !== []): ?>
    <section aria-labelledby="shared-lists">
        <h2 class="pms-section-title" id="shared-lists"><?= esc(lang('Browse.lists.sharedWithYou')) ?></h2>
        <ul class="list-group">
            <?php foreach ($lists['shared'] as $list): ?>
                <li class="list-group-item d-flex flex-wrap align-items-center column-gap-3">
                    <a class="text-break" dir="auto" href="/lists/<?= $list['id'] ?>"><?= esc($list['name']) ?></a>
                    <span class="small text-body-secondary" dir="auto"><?= esc(lang('Browse.lists.by', [$list['owner']])) ?></span>
                    <span class="small text-body-secondary ms-auto"><?= esc(lang('Browse.lists.count', [$list['count']])) ?></span>
                </li>
            <?php endforeach ?>
        </ul>
    </section>
<?php endif ?>
<?= $this->endSection() ?>
