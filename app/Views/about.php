<?php /** Variables: $components (name and license pairs), $tmdbLogo (address or null). */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3 mb-3"><?= esc(lang('App.about.title')) ?></h1>
<section class="pms-panel mb-3">
    <h2 class="h5"><?= esc(lang('App.name')) ?></h2>
    <p class="mb-0"><?= esc(lang('App.about.license')) ?></p>
</section>
<?php if ($update !== null): ?>
    <section class="pms-panel mb-3" aria-labelledby="about-update">
        <h2 class="h5" id="about-update"><?= esc(lang('Admin.update.title')) ?></h2>
        <?= view('Modules\Admin\Views\update_panel', $update + ['back' => 'about'], ['saveData' => false]) ?>
    </section>
<?php endif ?>
<section class="pms-panel mb-3" aria-labelledby="about-tmdb">
    <h2 class="h5" id="about-tmdb"><?= esc(lang('App.about.metadata')) ?></h2>
    <?php if ($tmdbLogo !== null): ?>
        <p><img class="pms-tmdb-logo" src="<?= esc($tmdbLogo, 'attr') ?>" alt="<?= esc(lang('App.about.tmdbLogo'), 'attr') ?>"></p>
    <?php endif ?>
    <?php // TMDB's required wording is English, in every language. ?>
    <p class="mb-0" lang="en" dir="ltr"><?= esc(lang('App.about.tmdbNotice')) ?></p>
</section>
<section class="pms-panel">
    <h2 class="h5"><?= esc(lang('App.about.components')) ?></h2>
    <ul class="list-unstyled mb-0" dir="ltr">
        <?php foreach ($components as [$name, $license]): ?>
            <li><?= esc($name) ?> <span class="text-body-secondary"><?= esc($license) ?></span></li>
        <?php endforeach ?>
    </ul>
</section>
<?= $this->endSection() ?>
