<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h2 text-center my-4"><?= esc(lang('Identity.profiles.choose')) ?></h1>
<?php if ($profiles === []): ?>
    <p class="text-center text-body-secondary"><?= esc(lang('Identity.profiles.none')) ?></p>
<?php else: ?>
    <ul class="pms-profiles list-unstyled">
        <?php foreach ($profiles as $profile): ?>
            <li class="text-center">
                <?php if ($profile->hasPin()): ?>
                    <a class="pms-profile" href="/profiles/<?= $profile->id ?>/pin">
                        <img class="pms-avatar mb-2" src="/assets/avatars/<?= esc($profile->avatar, 'attr') ?>.svg" alt="">
                        <span class="d-block" dir="auto"><?= esc($profile->name) ?></span>
                        <span class="d-flex align-items-center gap-1 small text-body-secondary">
                            <?= icon('lock') ?> <?= esc(lang('Identity.profiles.locked')) ?>
                        </span>
                    </a>
                <?php else: ?>
                    <form method="post" action="/profiles/<?= $profile->id ?>/select">
                        <?= csrf_field() ?>
                        <button class="pms-profile" type="submit">
                            <img class="pms-avatar mb-2" src="/assets/avatars/<?= esc($profile->avatar, 'attr') ?>.svg" alt="">
                            <span class="d-block" dir="auto"><?= esc($profile->name) ?></span>
                        </button>
                    </form>
                <?php endif ?>
                <a class="d-block small py-2" href="/profiles/<?= $profile->id ?>/edit"
                   aria-label="<?= esc(lang('Identity.profiles.editNamed', [$profile->name]), 'attr') ?>">
                    <?= esc(lang('Identity.profiles.edit')) ?>
                </a>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
<p class="text-center mt-4">
    <a class="btn btn-outline-primary" href="/profiles/new"><?= icon('plus') ?><?= esc(lang('Identity.profiles.add')) ?></a>
</p>
<?= $this->endSection() ?>
