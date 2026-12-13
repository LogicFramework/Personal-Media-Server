<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('AccessAdmin.members.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('AccessAdmin.members.intro')) ?> <a href="/admin/invitations"><?= esc(lang('AccessAdmin.members.invite')) ?></a></p>
<section class="pms-panel">
    <?php if ($members === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('AccessAdmin.members.none')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <caption class="visually-hidden"><?= esc(lang('AccessAdmin.members.title')) ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?= esc(lang('AccessAdmin.members.email')) ?></th>
                        <th scope="col"><?= esc(lang('AccessAdmin.members.role')) ?></th>
                        <th scope="col"><?= esc(lang('AccessAdmin.members.state')) ?></th>
                        <th scope="col"><?= esc(lang('AccessAdmin.members.accessEnd')) ?></th>
                        <th scope="col"><?= esc(lang('AccessAdmin.members.lastSeen')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($members as $m): ?>
                        <?php $badge = ['active' => 'text-bg-success', 'suspended' => 'text-bg-danger', 'expired' => 'text-bg-secondary'][$m['state']] ?? 'text-bg-secondary'; ?>
                        <tr>
                            <th scope="row" class="fw-normal">
                                <a class="text-break" dir="ltr" href="/admin/members/<?= (int) $m['user_id'] ?>"><?= esc((string) $m['email']) ?></a>
                            </th>
                            <td><?= esc(lang('AccessAdmin.roles.' . ((int) $m['is_admin'] === 1 ? 'admin' : 'member'))) ?></td>
                            <td><span class="badge <?= $badge ?>"><?= esc(lang('AccessAdmin.states.' . $m['state'])) ?></span></td>
                            <td dir="ltr"><?= $m['access_expires_at'] === null ? esc(lang('AccessAdmin.members.noEnd')) : esc($when((int) $m['access_expires_at'])) ?></td>
                            <td dir="ltr"><?= $m['web_last'] === null ? esc(lang('AccessAdmin.members.never')) : esc($when((int) $m['web_last'])) ?></td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
