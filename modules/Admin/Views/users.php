<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<div class="d-flex flex-wrap align-items-center gap-3 mb-3">
    <h1 class="h3 mb-0 me-auto"><?= esc(lang('Admin.users.title')) ?></h1>
    <a class="btn btn-primary" href="/admin/invitations"><?= icon('plus') ?><?= esc(lang('Admin.users.invite')) ?></a>
</div>
<section class="pms-panel">
    <ul class="list-group list-group-flush">
        <?php foreach ($accounts as $account): ?>
            <li class="list-group-item d-flex flex-wrap align-items-center gap-2 px-0">
                <a class="me-auto text-break" href="/admin/users/<?= $account['id'] ?>" dir="auto"><?= esc($account['username']) ?></a>
                <span class="pms-tag"><?= esc(lang($account['isAdmin'] ? 'Admin.users.roles.admin' : 'Admin.users.roles.member')) ?></span>
                <?php if ($account['isDisabled']): ?>
                    <span class="pms-tag pms-tag-warning"><?= esc(lang('Admin.users.disabledTag')) ?></span>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
</section>
<?= $this->endSection() ?>
