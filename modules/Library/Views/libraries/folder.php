<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-wide">
    <a class="pms-back" href="/libraries/<?= $library->id ?>"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc($library->name) ?></a>
    <div class="pms-panel">
        <h1 class="h3 mb-1"><?= esc(lang('Library.web.addFolder')) ?></h1>
        <p class="text-body-secondary text-break" dir="auto"><?= esc($library->name) ?></p>
        <?= view('Modules\Library\Views\libraries\picker', ['address' => $address, 'starts' => $starts, 'folder' => $folder, 'hasRoots' => $hasRoots], ['saveData' => false]) ?>

        <?php if ($folder !== null): ?>
            <form method="post" action="/libraries/<?= $library->id ?>/folders">
                <?= csrf_field() ?>
                <input type="hidden" name="root" value="<?= esc($folder['root'], 'attr') ?>">
                <input type="hidden" name="path" value="<?= esc($folder['path'], 'attr') ?>">
                <button class="btn btn-primary" type="submit"><?= esc(lang('Library.web.addThis')) ?></button>
            </form>
        <?php endif ?>
        <a class="btn btn-link px-0 mt-2" href="/libraries/<?= $library->id ?>"><?= esc(lang('Library.web.cancel')) ?></a>
    </div>
</div>
<?= $this->endSection() ?>
