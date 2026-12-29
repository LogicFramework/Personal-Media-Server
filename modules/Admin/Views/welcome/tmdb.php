<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel">
    <?= view('Modules\Admin\Views\welcome\header', ['number' => $number, 'heading' => lang('Admin.welcome.tmdb.title'), 'intro' => lang('Admin.welcome.tmdb.intro')], ['saveData' => false]) ?>

    <?php if ($tokenSet): ?>
        <div class="alert alert-success" role="status"><?= esc(lang($tokenInEnv ? 'Admin.welcome.tmdb.inEnv' : 'Admin.welcome.tmdb.set')) ?></div>
    <?php else: ?>
        <ol>
            <li><?= esc(lang('Admin.welcome.tmdb.how1')) ?> <a href="<?= esc('https://www.themoviedb.org/settings/api', 'attr') ?>" target="_blank" rel="noopener noreferrer"><?= esc('themoviedb.org/settings/api') ?></a></li>
            <li><?= esc(lang('Admin.welcome.tmdb.how2')) ?></li>
        </ol>
        <form method="post" action="/welcome/tmdb" class="mb-3" autocomplete="off">
            <?= csrf_field() ?>
            <label class="form-label" for="tmdb_token"><?= esc(lang('Admin.setup.tmdb.label')) ?></label>
            <input class="form-control mb-2" id="tmdb_token" name="tmdb_token" type="password" minlength="20" maxlength="1000"
                   required autocomplete="off" spellcheck="false">
            <button class="btn btn-primary" type="submit"><?= esc(lang('Admin.setup.tmdb.save')) ?></button>
        </form>
    <?php endif ?>

    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-quiet" href="<?= esc($back, 'attr') ?>"><?= esc(lang('Admin.welcome.back')) ?></a>
        <form method="post" action="/welcome/skip/tmdb">
            <?= csrf_field() ?>
            <button class="btn <?= $tokenSet ? 'btn-primary' : 'btn-quiet' ?>" type="submit"><?= esc(lang($tokenSet ? 'Admin.welcome.continue' : 'Admin.welcome.skip')) ?></button>
        </form>
    </div>
    <?= view('components/credit', [], ['saveData' => false]) ?>
</div>
<?= $this->endSection() ?>
