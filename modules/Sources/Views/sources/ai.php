<?php
/** AI providers and limits. Variables: $providers, $usage, $limits, $kinds, $needsPassword, $section, $tab. */
$password = static fn (string $prefix): string => $needsPassword
    ? view('Modules\Library\Views\libraries\password', ['prefix' => $prefix], ['saveData' => false])
    : '';
$flag = static fn (mixed $v): bool => $v === true || $v === 't' || $v === '1' || $v === 1;
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\Admin\Views\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Sources.web.title')) ?></h1>
<?= view('Modules\Sources\Views\sources\tabs', ['tab' => $tab], ['saveData' => false]) ?>
<p class="text-body-secondary"><?= esc(lang('Sources.ai.help')) ?></p>

<div class="row g-3 align-items-start">
<div class="col-lg-7">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Sources.ai.providers')) ?></h2>
        <?php if ($providers === []): ?>
            <p class="text-body-secondary mb-0"><?= esc(lang('Sources.ai.none')) ?></p>
        <?php endif ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($providers as $provider): ?>
                <li class="list-group-item bg-transparent px-0">
                    <strong dir="auto"><?= esc($provider['label']) ?></strong>
                    <span class="small text-body-secondary">· <?= esc($provider['kind'] . ' · ' . $provider['model']) ?></span>
                    <span class="badge text-bg-<?= $flag($provider['enabled']) ? 'success' : 'secondary' ?>"><?= esc(lang($flag($provider['enabled']) ? 'Sources.ai.on' : 'Sources.ai.off')) ?></span>
                    <span class="d-block small text-body-secondary"><?= esc(lang($flag($provider['has_key'] ?? ($provider['api_key_encrypted'] ?? false)) ? 'Sources.ai.keyStored' : 'Sources.ai.noKey')) ?></span>
                    <form method="post" action="/admin/sources/ai/providers/<?= (int) $provider['id'] ?>/enabled" class="mt-1"><?= csrf_field() ?>
                        <input type="hidden" name="enabled" value="<?= $flag($provider['enabled']) ? '0' : '1' ?>">
                        <?= $password('enabled-' . (int) $provider['id']) ?>
                        <button class="btn btn-sm btn-outline-secondary" type="submit"><?= esc(lang($flag($provider['enabled']) ? 'Sources.ai.disable' : 'Sources.ai.enable')) ?></button>
                    </form>
                    <form method="post" action="/admin/sources/ai/providers/<?= (int) $provider['id'] ?>/key" class="mt-2"><?= csrf_field() ?>
                        <label class="form-label small" for="key-<?= (int) $provider['id'] ?>"><?= esc(lang('Sources.ai.newKey')) ?></label>
                        <input class="form-control form-control-sm mb-2" id="key-<?= (int) $provider['id'] ?>" name="api_key" type="password" autocomplete="off" maxlength="500">
                        <?= $password('key-' . (int) $provider['id']) ?>
                        <button class="btn btn-sm btn-outline-secondary" type="submit"><?= esc(lang('Sources.ai.replaceKey')) ?></button>
                    </form>
                </li>
            <?php endforeach ?>
        </ul>
    </section>

    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Sources.ai.add')) ?></h2>
        <form method="post" action="/admin/sources/ai/providers"><?= csrf_field() ?>
            <div class="mb-2">
                <label class="form-label" for="kind"><?= esc(lang('Sources.ai.kind')) ?></label>
                <select class="form-select" id="kind" name="kind" required>
                    <?php foreach ($kinds as $kind): ?><option value="<?= $kind ?>"><?= esc($kind) ?></option><?php endforeach ?>
                </select>
            </div>
            <div class="mb-2"><label class="form-label" for="label"><?= esc(lang('Sources.ai.label')) ?></label>
                <input class="form-control" id="label" name="label" maxlength="60" required></div>
            <div class="mb-2"><label class="form-label" for="model"><?= esc(lang('Sources.ai.model')) ?></label>
                <input class="form-control" id="model" name="model" maxlength="100" required dir="ltr"></div>
            <div class="mb-2"><label class="form-label" for="base_url"><?= esc(lang('Sources.ai.address')) ?></label>
                <input class="form-control" id="base_url" name="base_url" type="url" maxlength="300" dir="ltr" aria-describedby="base_url-help">
                <div class="form-text" id="base_url-help"><?= esc(lang('Sources.ai.addressHelp')) ?></div></div>
            <div class="mb-2"><label class="form-label" for="api_key"><?= esc(lang('Sources.ai.key')) ?></label>
                <input class="form-control" id="api_key" name="api_key" type="password" autocomplete="off" maxlength="500" aria-describedby="api_key-help">
                <div class="form-text" id="api_key-help"><?= esc(lang('Sources.ai.keyHelp')) ?></div></div>
            <div class="row g-2 mb-3">
                <div class="col"><label class="form-label" for="input_price"><?= esc(lang('Sources.ai.inputPrice')) ?></label>
                    <input class="form-control" id="input_price" name="input_price" type="number" step="any" min="0" value="0"></div>
                <div class="col"><label class="form-label" for="output_price"><?= esc(lang('Sources.ai.outputPrice')) ?></label>
                    <input class="form-control" id="output_price" name="output_price" type="number" step="any" min="0" value="0"></div>
                <div class="col"><label class="form-label" for="currency"><?= esc(lang('Sources.ai.currency')) ?></label>
                    <input class="form-control" id="currency" name="currency" maxlength="3" value="USD"></div>
            </div>
            <?= $password('add') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.ai.addButton')) ?></button>
        </form>
    </section>
</div>

<div class="col-lg-5">
    <section class="pms-panel mb-3">
        <h2 class="h5"><?= esc(lang('Sources.ai.usage')) ?></h2>
        <dl class="mb-0">
            <dt><?= esc(lang('Sources.ai.requests')) ?></dt><dd><?= (int) $usage['requests'] ?></dd>
            <dt><?= esc(lang('Sources.ai.tokens')) ?></dt><dd><?= (int) $usage['tokens'] ?></dd>
            <dt><?= esc(lang('Sources.ai.cost')) ?></dt><dd><?= esc(number_format((float) $usage['cost'], 4)) ?></dd>
        </dl>
    </section>
    <section class="pms-panel">
        <h2 class="h5"><?= esc(lang('Sources.ai.limits')) ?></h2>
        <p class="small text-body-secondary"><?= esc(lang('Sources.ai.limitsHelp')) ?></p>
        <form method="post" action="/admin/sources/ai/limits"><?= csrf_field() ?>
            <?php foreach (['aiMonthlyBudget' => $limits->monthlyBudget, 'aiMonthlyRequests' => $limits->monthlyRequests, 'aiMonthlyTokens' => $limits->monthlyTokens, 'aiRequestsPerSourcePerDay' => $limits->requestsPerSourcePerDay, 'aiMaxInputTokens' => $limits->maxInputTokens, 'aiMaxOutputTokens' => $limits->maxOutputTokens] as $name => $value): ?>
                <div class="mb-2"><label class="form-label" for="<?= $name ?>"><?= esc(lang('Sources.ai.fields.' . $name)) ?></label>
                    <input class="form-control" id="<?= $name ?>" name="<?= $name ?>" type="number" step="any" min="0" required value="<?= esc((string) $value, 'attr') ?>"></div>
            <?php endforeach ?>
            <?= $password('limits') ?>
            <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.ai.saveLimits')) ?></button>
        </form>
    </section>
</div>
</div>
<?= $this->endSection() ?>
