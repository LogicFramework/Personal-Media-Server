<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<article class="mx-auto col-lg-8">
    <div class="pms-art pms-art-<?= $item->art ?> pms-backdrop"><?= icon('movie') ?></div>
    <h1 class="h2 mt-3 mb-1" dir="auto"><?= esc($item->name) ?></h1>
    <p class="text-body-secondary"><?= esc((string) $item->year) ?> · <?= esc(lang('Preview.minutes', [$item->minutes])) ?> · <?= esc(lang('Preview.genres.' . $item->genre)) ?></p>
    <button type="button" class="btn btn-primary btn-lg w-100" data-cast="<?= esc($item->name, 'attr') ?>" data-art="<?= $item->art ?>">
        <?= icon('cast') ?><?= esc(lang($item->percent > 0 ? 'Preview.resumeOnTv' : 'Preview.playOnTv')) ?>
    </button>
    <div class="pms-actions mt-2 mb-3">
        <button type="button" class="btn btn-quiet"><?= icon('play') ?><?= esc(lang('Preview.playHere')) ?></button>
        <button type="button" class="btn btn-quiet" data-bs-toggle="button" aria-pressed="false"><?= icon('bookmark') ?><?= esc(lang('App.nav.mylist')) ?></button>
        <button type="button" class="btn btn-quiet" data-bs-toggle="button" aria-pressed="false"><?= icon('heart') ?><?= esc(lang('Preview.favorite')) ?></button>
        <button type="button" class="btn btn-quiet<?= $item->watched ? ' active' : '' ?>" data-bs-toggle="button" aria-pressed="<?= $item->watched ? 'true' : 'false' ?>"><?= icon('check') ?><?= esc(lang('Preview.watched')) ?></button>
    </div>
    <p><?= esc(lang('Preview.overview')) ?></p>
    <h2 class="pms-section-title"><?= esc(lang('Preview.cast')) ?></h2>
    <ul class="pms-cast-list list-unstyled">
        <?php foreach ($cast as $index => $person): ?>
            <li class="d-flex align-items-center gap-2">
                <span class="pms-initial pms-art-<?= $index + 3 ?>" aria-hidden="true"><?= esc(mb_substr($person, 0, 1)) ?></span>
                <span dir="auto"><?= esc($person) ?></span>
            </li>
        <?php endforeach ?>
    </ul>
</article>
<?= $this->endSection() ?>

<?= $this->section('dock') ?>
<?= view('components/remote', [], ['saveData' => false]) ?>
<?= $this->endSection() ?>
