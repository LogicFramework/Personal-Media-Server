<?php $profile = service('activeProfile')->current(auth()->user()) ?>
<div class="dropdown">
    <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle d-flex align-items-center gap-2"
            data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= esc(lang('Identity.menu.label'), 'attr') ?>">
        <?php if ($profile !== null): ?>
            <img class="pms-avatar-small" src="/assets/avatars/<?= esc($profile->avatar, 'attr') ?>.svg" alt="">
            <span dir="auto"><?= esc($profile->name) ?></span>
        <?php else: ?>
            <span><?= esc(lang('Identity.menu.noProfile')) ?></span>
        <?php endif ?>
    </button>
    <ul class="dropdown-menu dropdown-menu-end">
        <li><span class="dropdown-item-text text-body-secondary small" dir="auto"><?= esc((string) auth()->user()->username) ?></span></li>
        <li><a class="dropdown-item" href="/profiles"><?= esc(lang('Identity.menu.switch')) ?></a></li>
        <?php if ($profile !== null): ?>
            <li><a class="dropdown-item" href="/profiles/<?= $profile->id ?>/edit"><?= esc(lang('Identity.menu.edit')) ?></a></li>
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
