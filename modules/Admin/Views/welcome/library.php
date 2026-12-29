<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-wide">
    <div class="pms-panel">
        <?= view('Modules\Admin\Views\welcome\header', ['number' => $number, 'heading' => lang('Admin.welcome.library.title'), 'intro' => lang('Admin.welcome.library.intro')], ['saveData' => false]) ?>

        <?php if ($libraries !== []): ?>
            <h2 class="h6 text-body-secondary"><?= esc(lang('Admin.welcome.library.made')) ?></h2>
            <ul class="list-group mb-3">
                <?php foreach ($libraries as $library): ?>
                    <li class="list-group-item d-flex gap-2 align-items-baseline">
                        <strong class="me-auto text-break" dir="auto"><?= esc($library->name) ?></strong>
                        <span class="text-body-secondary small"><?= esc(lang('Library.web.kinds.' . $library->kind->value)) ?></span>
                    </li>
                <?php endforeach ?>
            </ul>
            <p class="d-flex flex-wrap gap-2 align-items-center">
                <a class="btn btn-primary" href="/welcome/tmdb"><?= esc(lang('Admin.welcome.continue')) ?></a>
                <span class="text-body-secondary"><?= esc(lang('Admin.welcome.library.another')) ?></span>
            </p>
        <?php endif ?>

        <?php if (! $hasRoots): ?>
            <div class="alert alert-warning" role="status">
                <p class="mb-2"><?= esc(lang('Admin.welcome.library.noRoots')) ?></p>
                <pre class="mb-2"><code>PMS_MEDIA_PATH=/path/to/your/media</code></pre>
                <p class="mb-0"><?= esc(lang('Admin.welcome.library.noRootsThen')) ?></p>
            </div>
        <?php else: ?>
            <p class="text-body-secondary"><?= esc(lang('Library.web.chooseFolder')) ?></p>
            <?= view('Modules\Library\Views\libraries\picker', ['address' => $address, 'starts' => $starts, 'folder' => $folder, 'hasRoots' => $hasRoots], ['saveData' => false]) ?>

            <?php if ($folder !== null): ?>
                <form method="post" action="/welcome/library">
                    <?= csrf_field() ?>
                    <input type="hidden" name="root" value="<?= esc($folder['root'], 'attr') ?>">
                    <input type="hidden" name="path" value="<?= esc($folder['path'], 'attr') ?>">
                    <div class="mb-3">
                        <label class="form-label" for="name"><?= esc(lang('Library.web.name')) ?></label>
                        <input class="form-control" id="name" name="name" type="text" maxlength="100" required dir="auto"
                               autocomplete="off" value="<?= esc((string) (session('old_name') ?? basename(str_replace('\\', '/', (string) $folder['path']))), 'attr') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="kind"><?= esc(lang('Library.web.kind')) ?></label>
                        <select class="form-select" id="kind" name="kind" aria-describedby="kind-help">
                            <?php foreach ($kinds as $kind): ?>
                                <option value="<?= esc($kind->value, 'attr') ?>"><?= esc(lang('Library.web.kinds.' . $kind->value)) ?></option>
                            <?php endforeach ?>
                        </select>
                        <div class="form-text" id="kind-help"><?= esc(lang('Admin.welcome.library.kindHelp')) ?></div>
                    </div>
                    <button class="btn <?= $libraries === [] ? 'btn-primary' : 'btn-quiet' ?>" type="submit"><?= esc(lang('Library.web.createHere')) ?></button>
                </form>
            <?php endif ?>
        <?php endif ?>
    </div>
</div>
<?= $this->endSection() ?>
