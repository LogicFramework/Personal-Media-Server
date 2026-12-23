<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$password = static fn (string $prefix): string => $needsPassword
    ? view('components/password-confirm', ['prefix' => $prefix], ['saveData' => false])
    : '';
$base  = '/admin/members/' . $userId;
$badge = ['active' => 'text-bg-success', 'suspended' => 'text-bg-danger', 'expired' => 'text-bg-secondary'][$state] ?? 'text-bg-secondary';
?>
<p class="mb-2"><a href="/admin/members">&larr; <?= esc(lang('AccessAdmin.member.back')) ?></a></p>
<h1 class="h3 text-break" dir="ltr"><?= esc((string) $member['email']) ?></h1>
<p>
    <span class="badge <?= $badge ?>"><?= esc(lang('AccessAdmin.states.' . $state)) ?></span>
    <span class="text-body-secondary"><?= esc(lang('AccessAdmin.roles.' . ($isAdmin ? 'admin' : 'member'))) ?></span>
</p>

<div class="row g-3 align-items-start">
<div class="col-lg-7">
    <section class="pms-panel mb-3" aria-labelledby="effective-title">
        <h2 class="h5" id="effective-title"><?= esc(lang('AccessAdmin.member.effective')) ?></h2>
        <?php if ($state !== 'active'): ?>
            <div class="alert alert-warning"><?= esc(lang('AccessAdmin.member.reachesNothing.' . $state)) ?></div>
        <?php elseif ($effective['all']): ?>
            <p><?= esc(lang('AccessAdmin.member.reachesAll')) ?></p>
        <?php elseif ($effective['sources'] === []): ?>
            <p class="text-body-secondary"><?= esc(lang('AccessAdmin.member.reachesNone')) ?></p>
        <?php else: ?>
            <p><?= esc(lang('AccessAdmin.member.reachesSome', [count($effective['libraries']), count($effective['titles']), count($effective['collections'])])) ?></p>
        <?php endif ?>

        <h3 class="h6"><?= esc(lang('AccessAdmin.member.grants')) ?></h3>
        <p class="small text-body-secondary"><?= esc(lang('AccessAdmin.member.grantsHelp')) ?></p>
        <?php if ($grants === []): ?>
            <p class="text-body-secondary"><?= esc(lang('AccessAdmin.member.noGrants')) ?></p>
        <?php else: ?>
            <ul class="list-group list-group-flush mb-3">
                <?php foreach ($grants as $g): ?>
                    <li class="list-group-item px-0">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <div>
                                <span class="d-block" dir="auto"><?= esc($g['label_text']) ?></span>
                                <span class="d-block small text-body-secondary">
                                    <?= esc(lang('AccessAdmin.member.grantState.' . $g['status'])) ?>
                                    <?= $g['invitation_id'] === null ? '' : ' · ' . esc(lang('AccessAdmin.member.viaInvitation', [(int) $g['invitation_id']])) ?>
                                    <?= $g['expires_at'] === null ? '' : ' · ' . esc(lang('AccessAdmin.review.until', [$when((int) $g['expires_at'])])) ?>
                                </span>
                            </div>
                            <?php if ($g['status'] !== 'revoked'): ?>
                                <details>
                                    <summary class="small text-danger"><?= esc(lang('AccessAdmin.member.revokeGrant')) ?></summary>
                                    <form method="post" action="<?= $base ?>/grants/<?= (int) $g['id'] ?>/revoke" class="mt-2">
                                        <?= csrf_field() ?>
                                        <p class="small"><?= esc(lang('AccessAdmin.member.revokeGrantHelp')) ?></p>
                                        <?= $password('grant-' . (int) $g['id']) ?>
                                        <button class="btn btn-sm btn-danger" type="submit"><?= esc(lang('AccessAdmin.member.revokeGrant')) ?></button>
                                    </form>
                                </details>
                            <?php endif ?>
                        </div>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>

    <section class="pms-panel mb-3" aria-labelledby="sessions-title">
        <h2 class="h5" id="sessions-title"><?= esc(lang('AccessAdmin.member.sessions')) ?></h2>
        <?php if (\App\Support\Demo::on()): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('App.demo.notShown')) ?></p>
        <?php elseif ($sessions === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('AccessAdmin.member.noSessions')) ?></p>
        <?php else: ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($sessions as $s): ?>
                    <li class="list-group-item px-0 d-flex flex-wrap justify-content-between gap-2">
                        <div>
                            <strong class="d-block text-break" dir="auto"><?= esc((string) $s['name']) ?></strong>
                            <span class="d-block small text-body-secondary"><?= esc(lang('AccessAdmin.sessionKinds.' . $s['kind'])) ?></span>
                            <?php if ($s['last_used_at'] !== null): ?>
                                <span class="d-block small text-body-secondary" dir="ltr"><?= esc(lang('AccessAdmin.member.lastUsed', [str_replace('T', ' ', substr((string) $s['last_used_at'], 0, 16)) . ' UTC'])) ?></span>
                            <?php endif ?>
                        </div>
                        <form method="post" action="<?= $base ?>/sessions/<?= esc((string) $s['id'], 'attr') ?>/revoke">
                            <?= csrf_field() ?>
                            <button class="btn btn-sm btn-outline-danger" type="submit"><?= esc(lang('AccessAdmin.member.revokeSession')) ?></button>
                        </form>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
</div>

<div class="col-lg-5">
    <section class="pms-panel mb-3" aria-labelledby="email-title">
        <h2 class="h5" id="email-title"><?= esc(lang('AccessAdmin.member.emailTitle')) ?></h2>
        <p class="text-body-secondary" id="member-email-help"><?= esc(lang('AccessAdmin.member.emailHelp')) ?></p>
        <form method="post" action="<?= $base ?>/email">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="member-email"><?= esc(lang('AccessAdmin.member.emailLabel')) ?></label>
                <input class="form-control" id="member-email" name="email" type="email" maxlength="254" required dir="ltr" autocomplete="off"
                       value="<?= esc((string) $member['email'], 'attr') ?>" aria-describedby="member-email-help">
            </div>
            <?= $password('email') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('AccessAdmin.member.emailSave')) ?></button>
        </form>
    </section>

    <section class="pms-panel mb-3" aria-labelledby="limits-title">
        <h2 class="h5" id="limits-title"><?= esc(lang('AccessAdmin.member.limitsTitle')) ?></h2>
        <form method="post" action="<?= $base ?>/limits">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="member-end"><?= esc(lang('AccessAdmin.invite.accessEnd')) ?></label>
                <input class="form-control w-auto" id="member-end" name="access_end" type="date" value="<?= esc((string) $limits['access_end'], 'attr') ?>" aria-describedby="member-end-help">
                <div class="form-text" id="member-end-help"><?= esc(lang('AccessAdmin.member.accessEndHelp')) ?></div>
            </div>
            <?= view('Modules\Access\Views\admin\_limits', ['values' => $limits, 'heights' => $heights, 'ages' => $ages, 'prefix' => 'member'], ['saveData' => false]) ?>
            <div class="mt-3"><?= $password('limits') ?></div>
            <button class="btn btn-primary" type="submit"><?= esc(lang('AccessAdmin.member.saveLimits')) ?></button>
        </form>
    </section>

    <section class="pms-panel mb-3" aria-labelledby="control-title">
        <h2 class="h5" id="control-title"><?= esc(lang('AccessAdmin.member.control')) ?></h2>
        <?php if ($state === 'suspended'): ?>
            <p class="text-body-secondary"><?= esc(lang('AccessAdmin.member.suspendedHelp')) ?></p>
            <form method="post" action="<?= $base ?>/restore" class="mb-3">
                <?= csrf_field() ?>
                <?= $password('restore') ?>
                <button class="btn btn-primary" type="submit"><?= esc(lang('AccessAdmin.member.restore')) ?></button>
            </form>
        <?php elseif (! $isSelf): ?>
            <p class="text-body-secondary"><?= esc(lang('AccessAdmin.member.suspendHelp')) ?></p>
            <form method="post" action="<?= $base ?>/suspend" class="mb-3">
                <?= csrf_field() ?>
                <?= $password('suspend') ?>
                <button class="btn btn-danger" type="submit"><?= esc(lang('AccessAdmin.member.suspend')) ?></button>
            </form>
        <?php else: ?>
            <p class="text-body-secondary"><?= esc(lang('AccessAdmin.member.notSelf')) ?></p>
        <?php endif ?>

        <hr>
        <h3 class="h6"><?= esc(lang('AccessAdmin.member.revokeAll')) ?></h3>
        <p class="small text-body-secondary"><?= esc(lang('AccessAdmin.member.revokeAllHelp')) ?></p>
        <form method="post" action="<?= $base ?>/grants/revoke-all">
            <?= csrf_field() ?>
            <?= $password('revoke-all') ?>
            <button class="btn btn-outline-danger" type="submit"><?= esc(lang('AccessAdmin.member.revokeAll')) ?></button>
        </form>
    </section>
</div>
</div>
<?= $this->endSection() ?>
