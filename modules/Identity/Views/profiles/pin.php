<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel text-center">
    <img class="pms-avatar mb-3" src="/assets/avatars/<?= esc($profile->avatar, 'attr') ?>.svg" alt="">
    <h1 class="h4" dir="auto"><?= esc($profile->name) ?></h1>
    <form method="post" action="/profiles/<?= $profile->id ?>/select" class="mb-3">
        <?= csrf_field() ?>
        <label class="form-label" for="pin"><?= esc(lang('Identity.pin.label', [$profile->name])) ?></label>
        <input class="form-control form-control-lg pms-pin mb-3" id="pin" name="pin" type="password" inputmode="numeric"
               pattern="[0-9]{4,8}" minlength="4" maxlength="8" autocomplete="off" required autofocus>
        <div class="pms-keypad mb-3" data-pin-pad="pin" role="group" aria-label="<?= esc(lang('Identity.pin.keypad'), 'attr') ?>" hidden>
            <?php foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9'] as $digit): ?>
                <button type="button" class="btn btn-quiet" data-key="<?= $digit ?>"><?= $digit ?></button>
            <?php endforeach ?>
            <span></span>
            <button type="button" class="btn btn-quiet" data-key="0">0</button>
            <button type="button" class="btn btn-quiet" data-key="back"
                    aria-label="<?= esc(lang('Identity.pin.delete'), 'attr') ?>"><?= icon('backspace') ?></button>
        </div>
        <button class="btn btn-primary w-100" type="submit"><?= esc(lang('Identity.pin.submit')) ?></button>
    </form>
    <details class="text-start mb-3">
        <summary><?= esc(lang('Identity.pin.forgot')) ?></summary>
        <form method="post" action="/profiles/<?= $profile->id ?>/select" class="mt-2">
            <?= csrf_field() ?>
            <label class="form-label" for="password"><?= esc(lang('Identity.profiles.password')) ?></label>
            <input class="form-control mb-2" id="password" name="password" type="password" maxlength="255" required
                   autocomplete="current-password">
            <button class="btn btn-outline-primary w-100" type="submit"><?= esc(lang('Identity.pin.usePassword')) ?></button>
        </form>
    </details>
    <a class="d-inline-block py-2" href="/profiles"><?= esc(lang('Identity.pin.back')) ?></a>
</div>
<?= $this->endSection() ?>
