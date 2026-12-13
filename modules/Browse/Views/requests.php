<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<h1 class="h3 mb-3"><?= esc(lang('Browse.requests.title')) ?></h1>
<section class="pms-panel mb-3">
    <p><?= esc(lang('Browse.requests.help')) ?></p>
    <form method="post" action="/requests">
        <?= csrf_field() ?>
        <label class="form-label fw-semibold" for="request-text"><?= esc(lang('Browse.requests.label')) ?></label>
        <input class="form-control mb-2" id="request-text" name="text" type="text" maxlength="200" required dir="auto">
        <button class="btn btn-primary" type="submit"><?= esc(lang('Browse.requests.send')) ?></button>
    </form>
</section>
<?php if ($requests !== []): ?>
    <section class="pms-panel">
        <h2 class="h5"><?= esc(lang('Browse.requests.yours')) ?></h2>
        <ul class="list-group list-group-flush">
            <?php foreach ($requests as $r): ?>
                <li class="list-group-item px-0 d-flex flex-wrap gap-2 align-items-center">
                    <span class="me-auto text-break" dir="auto"><?= esc($r['text']) ?></span>
                    <span class="pms-tag"><?= esc(lang('Admin.requests.status.' . $r['status'])) ?></span>
                </li>
            <?php endforeach ?>
        </ul>
    </section>
<?php endif ?>
<?= $this->endSection() ?>
