<?php $profile = service('activeProfile')->current(auth()->user()) ?>
<div class="dropdown">
    <button type="button" class="btn btn-sm btn-quiet dropdown-toggle"
            data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= esc(lang('Identity.menu.label'), 'attr') ?>">
        <?php if ($profile !== null): ?>
            <img class="pms-avatar-small" src="/assets/avatars/<?= esc($profile->avatar, 'attr') ?>.svg" alt="">
            <span class="pms-account-name d-none d-sm-inline" dir="auto"><?= esc($profile->name) ?></span>
        <?php else: ?>
            <span><?= esc(lang('Identity.menu.noProfile')) ?></span>
        <?php endif ?>
    </button>
    <ul class="dropdown-menu dropdown-menu-end">
        <li><span class="dropdown-header text-truncate" dir="auto"><?= esc($profile !== null ? $profile->name : (string) auth()->user()->username) ?></span></li>
        <li><a class="dropdown-item" href="/account"><?= esc(lang('Identity.menu.account')) ?></a></li>
        <?php if ($profile !== null): ?>
            <li class="d-lg-none"><a class="dropdown-item" href="/calendar"><?= esc(lang('App.nav.calendar')) ?></a></li>
            <li><a class="dropdown-item" href="/lists"><?= esc(lang('Browse.lists.title')) ?></a></li>
            <li><a class="dropdown-item" href="/statistics"><?= esc(lang('Browse.stats.title')) ?></a></li>
            <?php if (! \App\Support\Demo::on()): ?>
                <li><a class="dropdown-item" href="/remote"><?= esc(lang('Playback.remote.title')) ?></a></li>
            <?php endif ?>
        <?php endif ?>
        <li><a class="dropdown-item" href="/servers"><?= esc(lang('Identity.menu.servers')) ?></a></li>
        <?php if ($profile !== null): ?>
            <li><a class="dropdown-item" href="/libraries"><?= esc(lang('Library.web.title')) ?></a></li>
            <?php if (auth()->user()->inGroup('admin')): ?>
                <li><a class="dropdown-item" href="/admin"><?= esc(lang('Admin.web.title')) ?></a></li>
            <?php endif ?>
        <?php endif ?>
        <?php if ($profile !== null && auth()->user()->inGroup(\Modules\Identity\Services\AccountService::ROLE_ADMIN)): ?>
            <li><a class="dropdown-item" href="/admin/review"><?= esc(lang('Catalog.correction.review')) ?></a></li>
        <?php endif ?>
        <?php $extra = new \ArrayObject(); \CodeIgniter\Events\Events::trigger('profile.menu', $extra) ?>
        <?php if ($profile !== null): ?>
            <?php foreach ($extra as $item): ?>
                <li><a class="dropdown-item" href="<?= esc($item['href'], 'attr') ?>"><?= esc($item['label']) ?></a></li>
            <?php endforeach ?>
        <?php endif ?>
        <li><button type="button" class="dropdown-item" data-tv-toggle aria-pressed="<?= tv_mode() ? 'true' : 'false' ?>"><?= esc(lang(tv_mode() ? 'App.tv.on' : 'App.tv.off')) ?></button></li>
        <li><a class="dropdown-item" href="/about"><?= esc(lang('App.about.title')) ?></a></li>
        <li><hr class="dropdown-divider"></li>
        <li>
            <form method="post" action="/logout">
                <?= csrf_field() ?>
                <button type="submit" class="dropdown-item"><?= esc(lang('Identity.menu.signOut')) ?></button>
            </form>
        </li>
    </ul>
</div>
