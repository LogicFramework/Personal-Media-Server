<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('components/admin-nav', ['section' => $section], ['saveData' => false]) ?>
<?php
$v        = $form->values;
$invalid  = static fn (string $f): string => isset($errors[$f]) ? ' is-invalid' : '';
$strings  = [
    'remove' => lang('AccessAdmin.picker.remove'), 'added' => lang('AccessAdmin.picker.added'), 'none' => lang('AccessAdmin.picker.none'),
    'found' => lang('AccessAdmin.picker.found'), 'failed' => lang('AccessAdmin.picker.failed'),
];
$isLink   = $v['kind'] === 'link';
$selected = $v['access'] === 'selected';
$pickers  = ['movie' => 'movies', 'series' => 'series', 'collection' => 'collections'];
?>
<h1 class="h3"><?= esc(lang('AccessAdmin.invite.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('AccessAdmin.invite.intro')) ?></p>

<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert" id="form-errors">
        <strong class="d-block"><?= esc(lang('AccessAdmin.invite.fixThese')) ?></strong>
        <ul class="mb-0">
            <?php foreach ($errors as $message): ?><li><?= esc((string) $message) ?></li><?php endforeach ?>
        </ul>
    </div>
<?php endif ?>

<form method="post" action="/admin/invitations/review" class="pms-panel mb-4" data-invite-form
      data-strings="<?= esc(json_encode($strings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'attr') ?>">
    <?= csrf_field() ?>
    <h2 class="h5"><?= esc(lang('AccessAdmin.invite.step1')) ?></h2>

    <fieldset class="mb-4">
        <legend class="form-label fs-6"><?= esc(lang('AccessAdmin.invite.kind')) ?></legend>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="kind" id="kind-email" value="email" aria-describedby="kind-email-help"<?= $isLink ? '' : ' checked' ?>>
            <label class="form-check-label" for="kind-email"><?= esc(lang('AccessAdmin.invite.kindEmail')) ?></label>
            <div class="form-text" id="kind-email-help"><?= esc(lang('AccessAdmin.invite.kindEmailHelp')) ?></div>
        </div>
        <div class="form-check mt-2">
            <input class="form-check-input" type="radio" name="kind" id="kind-link" value="link" aria-describedby="kind-link-help"<?= $isLink ? ' checked' : '' ?>>
            <label class="form-check-label" for="kind-link"><?= esc(lang('AccessAdmin.invite.kindLink')) ?></label>
            <div class="form-text" id="kind-link-help"><?= esc(lang('AccessAdmin.invite.kindLinkHelp')) ?></div>
        </div>
    </fieldset>

    <div class="mb-4" data-for-kind="email"<?= $isLink ? ' hidden' : '' ?>>
        <label class="form-label" for="invite-email"><?= esc(lang('AccessAdmin.invite.email')) ?></label>
        <input class="form-control<?= $invalid('email') ?>" id="invite-email" name="email" type="email" maxlength="254" autocomplete="off"
               autocapitalize="none" spellcheck="false" dir="ltr" aria-describedby="invite-email-help"
               value="<?= esc($v['email'], 'attr') ?>"<?= $isLink ? '' : ' required' ?>>
        <div class="form-text" id="invite-email-help"><?= esc(lang('AccessAdmin.invite.emailHelp')) ?></div>
    </div>

    <div class="mb-4">
        <label class="form-label" for="invite-label"><?= esc(lang('AccessAdmin.invite.label')) ?></label>
        <input class="form-control" id="invite-label" name="label" type="text" maxlength="100" dir="auto" autocomplete="off"
               aria-describedby="invite-label-help" value="<?= esc($v['label'], 'attr') ?>">
        <div class="form-text" id="invite-label-help"><?= esc(lang('AccessAdmin.invite.labelHelp')) ?></div>
    </div>

    <fieldset class="mb-4">
        <legend class="form-label fs-6"><?= esc(lang('AccessAdmin.invite.access')) ?></legend>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="access" id="access-all" value="all" aria-describedby="access-all-help"<?= $selected ? '' : ' checked' ?>>
            <label class="form-check-label" for="access-all"><?= esc(lang('AccessAdmin.invite.accessAll')) ?></label>
            <div class="form-text" id="access-all-help"><?= esc(lang('AccessAdmin.invite.accessAllHelp')) ?></div>
        </div>
        <div class="form-check mt-2">
            <input class="form-check-input" type="radio" name="access" id="access-selected" value="selected"<?= $selected ? ' checked' : '' ?>>
            <label class="form-check-label" for="access-selected"><?= esc(lang('AccessAdmin.invite.accessSelected')) ?></label>
        </div>

        <div class="mt-3 ps-4" data-for-access="selected"<?= $selected ? '' : ' hidden' ?>>
            <fieldset class="mb-3">
                <legend class="form-label small"><?= esc(lang('AccessAdmin.invite.libraries')) ?></legend>
                <?php if ($libraries === []): ?>
                    <p class="small text-body-secondary mb-0"><?= esc(lang('AccessAdmin.invite.noLibraries')) ?></p>
                <?php endif ?>
                <?php foreach ($libraries as $library): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="libraries[]" id="library-<?= (int) $library['id'] ?>" value="<?= (int) $library['id'] ?>"
                               <?= in_array((int) $library['id'], $v['libraries'], true) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="library-<?= (int) $library['id'] ?>" dir="auto"><?= esc((string) $library['name']) ?></label>
                    </div>
                <?php endforeach ?>
                <div class="form-text"><?= esc(lang('AccessAdmin.invite.librariesHelp')) ?></div>
            </fieldset>

            <?php foreach ($pickers as $kind => $key): ?>
                <div class="mb-3" data-picker="<?= $kind ?>">
                    <label class="form-label small" for="picker-<?= $kind ?>"><?= esc(lang('AccessAdmin.picker.' . $key)) ?></label>
                    <input class="form-control" id="picker-<?= $kind ?>" type="search" maxlength="80" autocomplete="off" dir="auto"
                           data-picker-input aria-controls="picker-<?= $kind ?>-results" aria-describedby="picker-<?= $kind ?>-help"
                           placeholder="<?= esc(lang('AccessAdmin.picker.placeholder'), 'attr') ?>">
                    <div class="form-text" id="picker-<?= $kind ?>-help"><?= esc(lang('AccessAdmin.picker.' . $key . 'Help')) ?></div>
                    <p class="visually-hidden" role="status" aria-live="polite" data-picker-status></p>
                    <ul class="list-unstyled mt-2 mb-2" id="picker-<?= $kind ?>-results" data-picker-results></ul>
                    <ul class="list-unstyled mb-0" data-picker-chosen aria-label="<?= esc(lang('AccessAdmin.picker.chosen'), 'attr') ?>">
                        <?php foreach ($picks as $value => $label): ?>
                            <?php if (str_starts_with($value, $kind . ':')): ?>
                                <li class="d-flex align-items-center gap-2 mb-1">
                                    <span class="text-break" dir="auto"><?= esc($label) ?></span>
                                    <input type="hidden" name="picks[]" value="<?= esc($value, 'attr') ?>">
                                    <button type="button" class="btn btn-sm btn-quiet" data-picker-remove
                                            aria-label="<?= esc(lang('AccessAdmin.picker.remove') . ': ' . $label, 'attr') ?>"><?= esc(lang('AccessAdmin.picker.remove')) ?></button>
                                </li>
                            <?php endif ?>
                        <?php endforeach ?>
                    </ul>
                </div>
            <?php endforeach ?>
            <p class="small text-body-secondary mb-0"><?= esc(lang('AccessAdmin.invite.collectionNote')) ?></p>
        </div>
    </fieldset>

    <div class="row g-3 mb-4">
        <div class="col-sm-6">
            <label class="form-label" for="invite-expiry"><?= esc(lang('AccessAdmin.invite.expiry')) ?></label>
            <select class="form-select" id="invite-expiry" name="expiry" aria-describedby="invite-expiry-help">
                <?php foreach (['24h', '7d', '30d', 'never'] as $e): ?>
                    <option value="<?= $e ?>"<?= $v['expiry'] === $e ? ' selected' : '' ?>><?= esc(lang('AccessAdmin.invite.expiries.' . $e)) ?></option>
                <?php endforeach ?>
            </select>
            <div class="form-text" id="invite-expiry-help"><?= esc(lang('AccessAdmin.invite.expiryHelp')) ?></div>
        </div>
        <div class="col-sm-6" data-for-kind="link"<?= $isLink ? '' : ' hidden' ?>>
            <label class="form-label" for="invite-uses"><?= esc(lang('AccessAdmin.invite.uses')) ?></label>
            <select class="form-select" id="invite-uses" name="uses" aria-describedby="invite-uses-help">
                <?php foreach (['1', '5', '10', 'custom', 'unlimited'] as $u): ?>
                    <option value="<?= $u ?>"<?= $v['uses'] === $u ? ' selected' : '' ?>><?= esc(lang('AccessAdmin.invite.usesOptions.' . $u)) ?></option>
                <?php endforeach ?>
            </select>
            <div class="form-text" id="invite-uses-help"><?= esc(lang('AccessAdmin.invite.usesHelp')) ?></div>
            <div class="mt-2" data-for-uses="custom"<?= $isLink && $v['uses'] === 'custom' ? '' : ' hidden' ?>>
                <label class="form-label small" for="invite-uses-custom"><?= esc(lang('AccessAdmin.invite.usesCustom')) ?></label>
                <input class="form-control<?= $invalid('uses') ?>" id="invite-uses-custom" name="uses_custom" type="number" inputmode="numeric" min="1" max="99999"
                       value="<?= esc($v['uses_custom'], 'attr') ?>">
            </div>
        </div>
        <div class="col-sm-6" data-for-kind="email"<?= $isLink ? ' hidden' : '' ?>>
            <span class="form-label d-block"><?= esc(lang('AccessAdmin.invite.uses')) ?></span>
            <p class="form-control-plaintext mb-0"><?= esc(lang('AccessAdmin.invite.usesEmail')) ?></p>
        </div>
    </div>

    <div class="mb-4">
        <label class="form-label" for="invite-end"><?= esc(lang('AccessAdmin.invite.accessEnd')) ?></label>
        <input class="form-control w-auto<?= $invalid('access_end') ?>" id="invite-end" name="access_end" type="date" value="<?= esc($v['access_end'], 'attr') ?>"
               aria-describedby="invite-end-help">
        <div class="form-text" id="invite-end-help"><?= esc(lang('AccessAdmin.invite.accessEndHelp')) ?></div>
    </div>

    <fieldset class="mb-4">
        <legend class="form-label fs-6"><?= esc(lang('AccessAdmin.limits.title')) ?></legend>
        <p class="small text-body-secondary"><?= esc(lang('AccessAdmin.limits.intro')) ?></p>
        <?= view('Modules\Access\Views\admin\_limits', ['values' => $v, 'heights' => $heights, 'ages' => $ages, 'prefix' => 'invite'], ['saveData' => false]) ?>
    </fieldset>

    <button class="btn btn-primary" type="submit"><?= esc(lang('AccessAdmin.invite.review')) ?></button>
</form>

<section class="pms-panel" aria-labelledby="invitations-list">
    <h2 class="h5" id="invitations-list"><?= esc(lang('AccessAdmin.list.title')) ?></h2>
    <?php if ($invitations === []): ?>
        <p class="text-body-secondary mb-0"><?= esc(lang('AccessAdmin.list.none')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle">
                <caption class="visually-hidden"><?= esc(lang('AccessAdmin.list.title')) ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?= esc(lang('AccessAdmin.list.for')) ?></th>
                        <th scope="col"><?= esc(lang('AccessAdmin.list.state')) ?></th>
                        <th scope="col"><?= esc(lang('AccessAdmin.list.usage')) ?></th>
                        <th scope="col"><?= esc(lang('AccessAdmin.list.expires')) ?></th>
                        <th scope="col"><?= esc(lang('AccessAdmin.list.accepted')) ?></th>
                        <th scope="col"><span class="visually-hidden"><?= esc(lang('AccessAdmin.list.actions')) ?></span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($invitations as $i): ?>
                        <?php
                        $max       = $i['max_uses'] === null ? null : (int) $i['max_uses'];
                        $remaining = $max === null ? null : max(0, $max - (int) $i['uses']);
                        $badge     = ['active' => 'text-bg-success', 'expired' => 'text-bg-secondary', 'used_up' => 'text-bg-secondary', 'revoked' => 'text-bg-danger'][$i['state']] ?? 'text-bg-secondary';
                        ?>
                        <tr>
                            <td>
                                <span class="d-block fw-semibold text-break" dir="auto"><?= esc($i['kind'] === 'email' ? (string) $i['email'] : lang('AccessAdmin.list.link')) ?></span>
                                <?php if ($i['label'] !== ''): ?><span class="d-block small text-body-secondary text-break" dir="auto"><?= esc((string) $i['label']) ?></span><?php endif ?>
                                <span class="d-block small text-body-secondary"><?= esc(implode('; ', $i['summary'])) ?></span>
                            </td>
                            <td><span class="badge <?= $badge ?>"><?= esc(lang('AccessAdmin.states.' . $i['state'])) ?></span></td>
                            <td>
                                <?= esc(lang('AccessAdmin.list.usedOf', [(int) $i['uses'], $max === null ? lang('AccessAdmin.list.unlimited') : (string) $max])) ?>
                                <?php if ($remaining !== null): ?><span class="d-block small text-body-secondary"><?= esc(lang('AccessAdmin.list.remaining', [$remaining])) ?></span><?php endif ?>
                            </td>
                            <td dir="ltr"><?= $i['expires_at'] === null ? esc(lang('AccessAdmin.invite.expiries.never')) : esc($when((int) $i['expires_at'])) ?></td>
                            <td>
                                <?php if ($i['history'] === []): ?>
                                    <span class="text-body-secondary">&ndash;</span>
                                <?php else: ?>
                                    <ul class="list-unstyled small mb-0">
                                        <?php foreach ($i['history'] as $h): ?>
                                            <li><span class="text-break" dir="ltr"><?= esc((string) $h['email']) ?></span> <span class="text-body-secondary" dir="ltr"><?= esc($when((int) $h['redeemed_at'])) ?></span></li>
                                        <?php endforeach ?>
                                    </ul>
                                <?php endif ?>
                            </td>
                            <td class="text-end">
                                <?php if ($i['state'] === 'active'): ?>
                                    <?php if ($i['kind'] === 'email'): ?>
                                        <details class="mb-1">
                                            <summary class="small"><?= esc(lang('AccessAdmin.list.resend')) ?></summary>
                                            <form method="post" action="/admin/invitations/<?= (int) $i['id'] ?>/resend" class="mt-2">
                                                <?= csrf_field() ?>
                                                <p class="small"><?= esc(lang('AccessAdmin.list.resendWarning')) ?></p>
                                                <?php if ($needsPassword): ?>
                                                    <?= view('components/password-confirm', ['prefix' => 'resend-' . (int) $i['id']], ['saveData' => false]) ?>
                                                <?php endif ?>
                                                <button class="btn btn-sm btn-outline-primary" type="submit"><?= esc(lang('AccessAdmin.list.resend')) ?></button>
                                            </form>
                                        </details>
                                    <?php endif ?>
                                    <details>
                                        <summary class="small text-danger"><?= esc(lang('AccessAdmin.list.revoke')) ?></summary>
                                        <form method="post" action="/admin/invitations/<?= (int) $i['id'] ?>/revoke" class="mt-2">
                                            <?= csrf_field() ?>
                                            <p class="small"><?= esc(lang('AccessAdmin.list.revokeWarning')) ?></p>
                                            <button class="btn btn-sm btn-danger" type="submit"><?= esc(lang('AccessAdmin.list.revoke')) ?></button>
                                        </form>
                                    </details>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
