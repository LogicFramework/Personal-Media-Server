<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.setup.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.setup.help')) ?></p>
<?php
$steps = [
    'roots'   => ['done' => $state['roots'], 'href' => null, 'optional' => false],
    'library' => ['done' => $state['library'], 'href' => '/libraries/new', 'optional' => false],
    'worker'  => ['done' => $state['worker'], 'href' => null, 'optional' => false],
    'tmdb'    => ['done' => $state['tmdb'], 'href' => null, 'optional' => true],
    'health'  => ['done' => $state['health'] === true, 'href' => '/admin/health', 'optional' => true],
];
?>
<section class="pms-panel">
    <ol class="list-group list-group-flush list-group-numbered">
        <?php foreach ($steps as $key => $step): ?>
            <li class="list-group-item px-0">
                <div class="d-flex flex-wrap gap-2 align-items-baseline">
                    <strong class="me-auto"><?= esc(lang('Admin.setup.steps.' . $key . '.title')) ?></strong>
                    <?php if ($step['optional']): ?>
                        <span class="badge text-bg-secondary"><?= esc(lang('Admin.setup.optional')) ?></span>
                    <?php endif ?>
                    <span class="badge <?= $step['done'] ? 'text-bg-success' : 'text-bg-warning' ?>">
                        <?= esc(lang($step['done'] ? 'Admin.setup.done' : 'Admin.setup.todo')) ?>
                    </span>
                </div>
                <p class="mb-1 mt-1"><?= esc(lang('Admin.setup.steps.' . $key . ($step['done'] ? '.doneText' : '.todoText'))) ?></p>
                <?php if ($key === 'tmdb' && ! $tokenInEnv): ?>
                    <form method="post" action="/admin/setup/tmdb" class="mt-2" autocomplete="off">
                        <?= csrf_field() ?>
                        <label class="form-label" for="tmdb_token"><?= esc(lang('Admin.setup.tmdb.label')) ?></label>
                        <input class="form-control mb-2" id="tmdb_token" name="tmdb_token" type="password" minlength="20" maxlength="1000"
                               required autocomplete="off" spellcheck="false" aria-describedby="tmdb-help">
                        <p class="form-text" id="tmdb-help">
                            <?= esc(lang('Admin.setup.tmdb.help')) ?>
                            <a href="https://www.themoviedb.org/settings/api" target="_blank" rel="noreferrer noopener">themoviedb.org</a>
                        </p>
                        <?= $needsPassword ? view('Modules\Library\Views\libraries\password', ['prefix' => 'tmdb'], ['saveData' => false]) : '' ?>
                        <button class="btn btn-primary btn-sm" type="submit"><?= esc(lang('Admin.setup.tmdb.save')) ?></button>
                    </form>
                    <?php if ($tokenSaved): ?>
                        <form method="post" action="/admin/setup/tmdb/remove" class="mt-2">
                            <?= csrf_field() ?>
                            <?= $needsPassword ? view('Modules\Library\Views\libraries\password', ['prefix' => 'tmdbRemove'], ['saveData' => false]) : '' ?>
                            <button class="btn btn-outline-danger btn-sm" type="submit"><?= esc(lang('Admin.setup.tmdb.remove')) ?></button>
                        </form>
                    <?php endif ?>
                <?php endif ?>
                <?php if ($step['href'] !== null && ! ($step['done'] && $key === 'library')): ?>
                    <a href="<?= esc($step['href'], 'attr') ?>"><?= esc(lang('Admin.setup.steps.' . $key . '.link')) ?></a>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ol>
</section>
<?= $this->endSection() ?>
