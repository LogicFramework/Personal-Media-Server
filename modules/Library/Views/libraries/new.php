<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-wide">
    <a class="pms-back" href="/libraries"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Library.web.title')) ?></a>
    <div class="pms-panel">
        <h1 class="h3 mb-3"><?= esc(lang('Library.web.create')) ?></h1>
        <p class="text-body-secondary"><?= esc(lang('Library.web.chooseFolder')) ?></p>
        <?= view('Modules\Library\Views\libraries\picker', ['address' => $address, 'starts' => $starts, 'folder' => $folder, 'hasRoots' => $hasRoots], ['saveData' => false]) ?>

        <?php if ($folder !== null): ?>
            <form method="post" action="/libraries">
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
                    <select class="form-select" id="kind" name="kind">
                        <?php foreach ($kinds as $kind): ?>
                            <option value="<?= esc($kind->value, 'attr') ?>"><?= esc(lang('Library.web.kinds.' . $kind->value)) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="interval"><?= esc(lang('Library.web.interval')) ?></label>
                    <input class="form-control" id="interval" name="interval" type="number" min="5" max="525600"
                           inputmode="numeric" aria-describedby="interval-help" value="1440">
                    <div class="form-text" id="interval-help"><?= esc(lang('Library.web.intervalHelp')) ?></div>
                </div>
                <button class="btn btn-primary" type="submit"><?= esc(lang('Library.web.createHere')) ?></button>
                <a class="btn btn-link" href="/libraries"><?= esc(lang('Library.web.cancel')) ?></a>
            </form>
        <?php else: ?>
            <a class="btn btn-link px-0" href="/libraries"><?= esc(lang('Library.web.cancel')) ?></a>
        <?php endif ?>
    </div>
</div>
<?= $this->endSection() ?>
