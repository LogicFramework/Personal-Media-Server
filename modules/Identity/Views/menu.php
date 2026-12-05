<?php $profile = service('activeProfile')->current(auth()->user()) ?>
<div class="dropdown">
    <button type="button" class="btn btn-sm btn-quiet dropdown-toggle"
            data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= esc(lang('Identity.menu.label'), 'attr') ?>">
        <?php if ($profile !== null): ?>
            <img class="pms-avatar-small" src="/assets/avatars/<?= esc($profile->avatar, 'attr') ?>.svg" alt="">
            <span class="d-none d-sm-inline" dir="auto"><?= esc($profile->name) ?></span>
        <?php else: ?>
            <span><?= esc(lang('Identity.menu.noProfile')) ?></span>
        <?php endif ?>
    </button>
    <ul class="dropdown-menu dropdown-menu-end">
        <li><span class="dropdown-item-text text-body-secondary small" dir="auto"><?= esc((string) auth()->user()->username) ?></span></li>
        <li><a class="dropdown-item" href="/profiles"><?= esc(lang('Identity.menu.switch')) ?></a></li>
        <?php if ($profile !== null): ?>
            <li><a class="dropdown-item" href="/profiles/<?= $profile->id ?>/edit"><?= esc(lang('Identity.menu.edit')) ?></a></li>
            <li><a class="dropdown-item" href="/libraries"><?= esc(lang('Library.web.title')) ?></a></li>
            <?php if (auth()->user()->inGroup('admin')): ?>
                <li><a class="dropdown-item" href="/admin"><?= esc(lang('Admin.web.title')) ?></a></li>
            <?php endif ?>
        <?php endif ?>
        <li><hr class="dropdown-divider"></li>
        <li>
            <form method="post" action="/logout">
                <?= csrf_field() ?>
                <button type="submit" class="dropdown-item"><?= esc(lang('Identity.menu.signOut')) ?></button>
            </form>
        </li>
    </ul>
</div>
