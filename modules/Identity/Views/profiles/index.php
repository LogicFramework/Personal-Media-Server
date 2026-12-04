<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3 text-center mb-4"><?= esc(lang('Identity.profiles.choose')) ?></h1>
<?php if ($profiles === []): ?>
    <p class="text-center text-body-secondary"><?= esc(lang('Identity.profiles.none')) ?></p>
<?php else: ?>
    <ul class="pms-profiles list-unstyled">
        <?php foreach ($profiles as $profile): ?>
            <li class="text-center">
                <?php if ($profile->hasPin()): ?>
                    <a class="btn btn-link text-decoration-none text-body" href="/profiles/<?= $profile->id ?>/pin">
                        <img class="pms-avatar d-block mx-auto mb-2" src="/assets/avatars/<?= esc($profile->avatar, 'attr') ?>.svg" alt="">
                        <span class="d-block" dir="auto"><?= esc($profile->name) ?></span>
                        <span class="d-block small text-body-secondary">
                            <span aria-hidden="true">&#128274;</span> <?= esc(lang('Identity.profiles.locked')) ?>
                        </span>
                    </a>
                <?php else: ?>
                    <form method="post" action="/profiles/<?= $profile->id ?>/select">
                        <?= csrf_field() ?>
                        <button class="btn btn-link text-decoration-none text-body" type="submit">
                            <img class="pms-avatar d-block mx-auto mb-2" src="/assets/avatars/<?= esc($profile->avatar, 'attr') ?>.svg" alt="">
                            <span class="d-block" dir="auto"><?= esc($profile->name) ?></span>
                        </button>
                    </form>
                <?php endif ?>
                <a class="d-block small" href="/profiles/<?= $profile->id ?>/edit"
                   aria-label="<?= esc(lang('Identity.profiles.editNamed', [$profile->name]), 'attr') ?>">
                    <?= esc(lang('Identity.profiles.edit')) ?>
                </a>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
<p class="text-center mt-4">
    <a class="btn btn-outline-primary" href="/profiles/new"><?= esc(lang('Identity.profiles.add')) ?></a>
</p>
<?= $this->endSection() ?>
