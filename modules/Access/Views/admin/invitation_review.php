<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$v      = $form->values;
$isLink = $v['kind'] === 'link';
$limits = [];

if ($v['max_streams'] !== '') { $limits[] = lang('AccessAdmin.review.streams', [$v['max_streams']]); }
if ($v['max_devices'] !== '') { $limits[] = lang('AccessAdmin.review.devices', [$v['max_devices']]); }
if ($v['max_height'] !== '') { $limits[] = lang('AccessAdmin.review.height', [$v['max_height']]); }
if ($v['max_age'] !== '') {
    $limits[] = lang('AccessAdmin.review.age', [$v['max_age']]);
    $limits[] = lang($v['allow_unrated'] ? 'AccessAdmin.review.unratedOn' : 'AccessAdmin.review.unratedOff');
}
$limits[] = lang($v['allow_transcoding'] ? 'AccessAdmin.review.transcodingOn' : 'AccessAdmin.review.transcodingOff');
$limits[] = lang($v['allow_download'] ? 'AccessAdmin.review.downloadOn' : 'AccessAdmin.review.downloadOff');
?>
<div class="pms-panel">
    <h1 class="h3"><?= esc(lang('AccessAdmin.review.title')) ?></h1>
    <p class="text-body-secondary"><?= esc(lang('AccessAdmin.review.intro', [$serverName])) ?></p>

    <dl class="mb-4">
        <dt><?= esc(lang('AccessAdmin.review.recipient')) ?></dt>
        <dd class="text-break" dir="auto"><?= esc($isLink ? lang('AccessAdmin.review.anyone') : $v['email']) ?></dd>

        <?php if ($v['label'] !== ''): ?>
            <dt><?= esc(lang('AccessAdmin.invite.label')) ?></dt>
            <dd class="text-break" dir="auto"><?= esc($v['label']) ?></dd>
        <?php endif ?>

        <dt><?= esc(lang('AccessAdmin.review.shared')) ?></dt>
        <dd>
            <ul class="mb-1">
                <?php foreach ($lines as $line): ?><li dir="auto"><?= esc($line) ?></li><?php endforeach ?>
            </ul>
            <?php if ($v['access'] === 'all'): ?><span class="small text-body-secondary"><?= esc(lang('AccessAdmin.review.futureAll')) ?></span><?php endif ?>
        </dd>

        <dt><?= esc(lang('AccessAdmin.review.linkValid')) ?></dt>
        <dd dir="auto"><?= $expiresAt === null ? esc(lang('AccessAdmin.invite.expiries.never')) : esc(lang('AccessAdmin.review.until', [$when($expiresAt)])) ?></dd>

        <dt><?= esc(lang('AccessAdmin.review.uses')) ?></dt>
        <dd><?= esc($maxUses === null ? lang('AccessAdmin.invite.usesOptions.unlimited') : lang('AccessAdmin.review.usesCount', [$maxUses])) ?></dd>

        <dt><?= esc(lang('AccessAdmin.review.accessEnd')) ?></dt>
        <dd><?= $accessEnd === null ? esc(lang('AccessAdmin.review.noEnd')) : esc($when($accessEnd)) ?></dd>

        <dt><?= esc(lang('AccessAdmin.review.limits')) ?></dt>
        <dd>
            <ul class="mb-0">
                <?php foreach ($limits as $limit): ?><li><?= esc($limit) ?></li><?php endforeach ?>
            </ul>
        </dd>
    </dl>

    <div class="alert alert-info" role="note"><?= esc(lang('AccessAdmin.review.neverSignsIn')) ?></div>
    <?php if (! $isLink): ?>
        <p class="small text-body-secondary"><?= esc(lang('AccessAdmin.review.mailNote')) ?></p>
    <?php endif ?>

    <?php if ($refusal !== null): ?>
        <div class="alert alert-danger" role="alert"><?= esc($refusal) ?></div>
    <?php endif ?>

    <form method="post" action="/admin/invitations">
        <?= csrf_field() ?>
        <?= view('Modules\Access\Views\admin\_invitation_hidden', ['form' => $form], ['saveData' => false]) ?>
        <?php if ($needsPassword): ?>
            <?= view('components/password-confirm', ['prefix' => 'invite'], ['saveData' => false]) ?>
        <?php endif ?>
        <button class="btn btn-primary" type="submit"><?= esc(lang($isLink ? 'AccessAdmin.review.createLink' : 'AccessAdmin.review.createEmail')) ?></button>
        <button class="btn btn-quiet" type="submit" formaction="/admin/invitations/edit" formnovalidate><?= esc(lang('AccessAdmin.review.back')) ?></button>
    </form>
</div>
<?= $this->endSection() ?>
