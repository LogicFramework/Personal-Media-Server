<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.requests.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.requests.help')) ?></p>
<section class="pms-panel">
    <?php if ($requests === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.requests.none')) ?></p><?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($requests as $r): ?>
            <li class="list-group-item px-0">
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <span class="me-auto text-break" dir="auto"><strong><?= esc($r['username']) ?></strong>: <?= esc($r['text']) ?></span>
                    <span class="pms-tag <?= ['open' => 'pms-tag-warning', 'done' => 'pms-tag-ok'][$r['status']] ?? '' ?>"><?= esc(lang('Admin.requests.status.' . $r['status'])) ?></span>
                </div>
                <div class="d-flex flex-wrap gap-2 align-items-center mt-1">
                    <span class="small text-body-secondary" dir="ltr"><?= esc($r['createdAt'] . ' UTC') ?></span>
                    <?php foreach (['open', 'done', 'declined'] as $status): ?>
                        <?php if ($status !== $r['status']): ?>
                            <form method="post" action="/admin/requests/<?= $r['id'] ?>">
                                <?= csrf_field() ?><input type="hidden" name="status" value="<?= $status ?>">
                                <button class="btn btn-sm btn-outline-secondary" type="submit"><?= esc(lang('Admin.requests.mark.' . $status)) ?></button>
                            </form>
                        <?php endif ?>
                    <?php endforeach ?>
                </div>
            </li>
        <?php endforeach ?>
    </ul>
</section>
<section class="pms-panel mt-3" aria-labelledby="wanted-heading">
    <h2 class="h5" id="wanted-heading"><?= esc(lang('Admin.requests.wanted.title')) ?></h2>
    <p class="small text-body-secondary"><?= esc(lang('Admin.requests.wanted.help')) ?></p>
    <?php if (($wanted ?? []) === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('Admin.requests.wanted.none')) ?></p>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($wanted as $w): ?>
                <li class="list-group-item px-0 d-flex flex-wrap gap-2 align-items-center">
                    <span class="me-auto text-break" dir="auto"><?= esc($w['name'] . ($w['year'] === null ? '' : ' (' . $w['year'] . ')')) ?></span>
                    <span class="pms-tag"><?= esc(lang('Admin.requests.wanted.count', [$w['profiles']])) ?></span>
                    <a class="small" target="_blank" rel="noopener noreferrer" href="<?= esc($w['tmdb']) ?>"><?= esc(lang('Discovery.tmdb')) ?></a>
                    <?php if ($w['imdb'] !== null): ?>
                        <a class="small" target="_blank" rel="noopener noreferrer" href="<?= esc($w['imdb']) ?>"><?= esc(lang('Discovery.imdb')) ?></a>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
