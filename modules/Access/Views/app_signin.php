<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel mt-md-5">
    <h1 class="h3 mb-3"><?= esc(lang('Access.native.title')) ?></h1>
    <?php if ($app !== null): ?>
        <p><?= esc(lang('Access.native.question', [$app['name'], $app['platform'], $server])) ?></p>
        <dl>
            <dt><?= esc(lang('Access.native.from')) ?></dt>
            <dd dir="ltr"><?= esc($app['address']) ?></dd>
            <dt><?= esc(lang('Access.native.asked')) ?></dt>
            <dd><?= esc(lang('Access.native.minutesAgo', [$app['minutes_ago']])) ?></dd>
        </dl>
        <p class="small text-body-secondary"><?= esc(lang('Access.native.warning')) ?></p>
        <form method="post" action="/app-signin" class="d-flex gap-2">
            <?= csrf_field() ?>
            <input type="hidden" name="code" value="<?= esc($code, 'attr') ?>">
            <button class="btn btn-primary" type="submit" name="action" value="approve"><?= esc(lang('Access.native.approve')) ?></button>
            <button class="btn btn-outline-secondary" type="submit" name="action" value="deny"><?= esc(lang('Access.native.deny')) ?></button>
        </form>
    <?php else: ?>
        <p><?= esc(lang('Access.native.unknown')) ?></p>
    <?php endif ?>
</div>
<?= $this->endSection() ?>
