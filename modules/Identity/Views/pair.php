<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="pms-narrow pms-panel">
    <h1 class="h3 mb-3"><?= esc(lang('Identity.pair.title')) ?></h1>
    <?php if ($pairing === null): ?>
        <?php if ($problem !== null): ?>
            <div class="alert alert-danger" role="alert"><?= esc($problem) ?></div>
        <?php endif ?>
        <form method="get" action="/pair">
            <label class="form-label" for="code"><?= esc(lang('Identity.pair.code')) ?></label>
            <input class="form-control mb-2" id="code" name="code" type="text" maxlength="20" required autofocus dir="ltr"
                   autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="code-help"
                   value="<?= esc($code, 'attr') ?>">
            <p class="form-text" id="code-help"><?= esc(lang('Identity.pair.codeHelp')) ?></p>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Identity.pair.next')) ?></button>
        </form>
    <?php else: ?>
        <p class="mb-1"><strong class="text-break" dir="auto"><?= esc($pairing['name']) ?></strong></p>
        <p class="text-body-secondary"><?= esc(lang('Identity.platforms.' . $pairing['platform'])) ?></p>
        <p><?= esc(lang('Identity.pair.warning', [(string) auth()->user()->username])) ?></p>
        <p><?= esc(lang('Identity.pair.ownScreen')) ?></p>
        <form method="post" action="/pair" class="d-flex flex-wrap gap-2">
            <?= csrf_field() ?>
            <input type="hidden" name="code" value="<?= esc($code, 'attr') ?>">
            <button class="btn btn-primary" type="submit" name="action" value="approve"><?= esc(lang('Identity.pair.approve')) ?></button>
            <button class="btn btn-quiet" type="submit" name="action" value="deny"><?= esc(lang('Identity.pair.deny')) ?></button>
        </form>
    <?php endif ?>
</div>
<?= $this->endSection() ?>
