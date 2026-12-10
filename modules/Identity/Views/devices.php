<?php
/**
 * The devices of an account, each with a way to remove it.
 *
 * @var list<\Modules\Identity\Services\Device> $devices
 * @var string                                  $base     address the removal forms post below
 * @var Closure(int): string                    $password fields to confirm the password, or ""
 */
?>
<?php if ($devices === []): ?>
    <p class="text-body-secondary mb-0"><?= esc(lang('Identity.devices.none')) ?></p>
<?php endif ?>
<ul class="list-group list-group-flush">
    <?php foreach ($devices as $device): ?>
        <li class="list-group-item px-0">
            <strong class="d-block text-break" dir="auto"><?= esc($device->name) ?></strong>
            <span class="d-block small text-body-secondary">
                <?= esc(lang('Identity.platforms.' . $device->platform)) ?> · <?= esc(lang('Identity.devices.scopes.' . $device->scope)) ?>
            </span>
            <?php if ($device->lastUsedAt !== null): ?>
                <span class="d-block small text-body-secondary">
                    <?= esc(lang('Identity.devices.lastUsed')) ?> <span dir="ltr"><?= esc(substr($device->lastUsedAt, 0, 16) . ' UTC') ?></span>
                </span>
            <?php endif ?>
            <details>
                <summary class="small text-danger"><?= esc(lang('Identity.devices.remove')) ?></summary>
                <form method="post" action="<?= esc($base) ?>/devices/<?= $device->id ?>/delete" class="mt-2">
                    <?= csrf_field() ?>
                    <p class="small"><?= esc(lang('Identity.devices.removeWarning')) ?></p>
                    <?= $password($device->id) ?>
                    <button class="btn btn-sm btn-danger" type="submit"><?= esc(lang('Identity.devices.remove')) ?></button>
                </form>
            </details>
        </li>
    <?php endforeach ?>
</ul>
