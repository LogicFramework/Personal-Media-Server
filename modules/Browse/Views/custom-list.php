<?php
/**
 * One list. Variables: $list (ListService::customList()), $cards (in the owner's order) and $accounts
 * (the others it can be shared with; for the owner only).
 */
$mine = $list['mine'];
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<a class="pms-back" href="/lists"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc(lang('Browse.lists.title')) ?></a>
<h1 class="h3 text-break" dir="auto"><?= esc($list['name']) ?></h1>
<p class="text-body-secondary">
    <?= esc($mine ? lang('Browse.lists.count', [count($cards)]) : lang('Browse.lists.by', [$list['owner']]) . ' · ' . lang('Browse.lists.count', [count($cards)])) ?>
</p>

<?php if ($cards === []): ?>
    <p class="pms-panel"><?= esc(lang($mine ? 'Browse.lists.emptyOwn' : 'Browse.lists.empty')) ?></p>
<?php else: ?>
    <ol class="list-group list-group-numbered mb-4 pms-custom-list">
        <?php foreach ($cards as $index => $card): ?>
            <li class="list-group-item d-flex align-items-center gap-3">
                <a class="d-flex align-items-center gap-3 flex-grow-1 text-reset text-decoration-none min-w-0" href="<?= esc($card->url, 'attr') ?>">
                    <?php if ($card->poster !== null): ?>
                        <span class="pms-art pms-poster pms-list-poster"><img src="<?= esc($card->poster, 'attr') ?>" alt="" loading="lazy" decoding="async"></span>
                    <?php endif ?>
                    <span class="text-break" dir="auto"><?= esc($card->name) ?><?php if ($card->year !== null): ?> <span class="text-body-secondary">(<?= $card->year ?>)</span><?php endif ?></span>
                </a>
                <?php if ($mine): ?>
                    <div class="d-flex gap-1 flex-none">
                        <?php foreach ([-1 => ['arrow-up', 'up', $index > 0], 1 => ['arrow-up', 'down', $index < count($cards) - 1]] as $step => [$symbol, $label, $possible]): ?>
                            <?php if ($possible): ?>
                                <form method="post" action="/lists/<?= $list['id'] ?>/items/<?= $card->id ?>/move">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="step" value="<?= $step ?>">
                                    <button type="submit" class="btn btn-sm btn-quiet pms-round<?= $step > 0 ? ' pms-flip-y' : '' ?>"
                                            aria-label="<?= esc(lang('Browse.lists.' . $label, [$card->name]), 'attr') ?>" title="<?= esc(lang('Browse.lists.' . $label, [$card->name]), 'attr') ?>"><?= icon($symbol) ?></button>
                                </form>
                            <?php endif ?>
                        <?php endforeach ?>
                        <form method="post" action="/lists/<?= $list['id'] ?>/items/<?= $card->id ?>/delete">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-quiet pms-round"
                                    aria-label="<?= esc(lang('Browse.lists.remove', [$card->name]), 'attr') ?>" title="<?= esc(lang('Browse.lists.remove', [$card->name]), 'attr') ?>"><?= icon('close') ?></button>
                        </form>
                    </div>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ol>
<?php endif ?>

<?php if ($mine): ?>
    <div class="row g-3">
        <section class="col-lg-6" aria-labelledby="list-share">
            <div class="pms-panel h-100">
                <h2 class="h5" id="list-share"><?= esc(lang('Browse.lists.shareTitle')) ?></h2>
                <p class="small text-body-secondary"><?= esc(lang('Browse.lists.shareHelp')) ?></p>
                <?php if ($accounts === []): ?>
                    <p class="small mb-0"><?= esc(lang('Browse.lists.nobodyElse')) ?></p>
                <?php else: ?>
                    <form method="post" action="/lists/<?= $list['id'] ?>/share">
                        <?= csrf_field() ?>
                        <?php foreach ($accounts as $account): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="accounts[]" value="<?= $account['id'] ?>" id="share-<?= $account['id'] ?>"
                                    <?= in_array($account['id'], $list['sharedWith'], true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="share-<?= $account['id'] ?>" dir="auto"><?= esc($account['username']) ?></label>
                            </div>
                        <?php endforeach ?>
                        <button type="submit" class="btn btn-sm btn-primary mt-2"><?= esc(lang('Browse.lists.saveShare')) ?></button>
                    </form>
                <?php endif ?>
            </div>
        </section>
        <section class="col-lg-6" aria-labelledby="list-settings">
            <div class="pms-panel h-100">
                <h2 class="h5" id="list-settings"><?= esc(lang('Browse.lists.settings')) ?></h2>
                <form class="d-flex flex-wrap gap-2 mb-3" method="post" action="/lists/<?= $list['id'] ?>/rename">
                    <?= csrf_field() ?>
                    <label class="visually-hidden" for="rename"><?= esc(lang('Browse.lists.name')) ?></label>
                    <input class="form-control pms-list-name" id="rename" name="name" type="text" maxlength="100" required dir="auto" value="<?= esc($list['name'], 'attr') ?>">
                    <button type="submit" class="btn btn-sm btn-quiet"><?= esc(lang('Browse.lists.rename')) ?></button>
                </form>
                <details class="pms-confirm">
                    <summary class="btn btn-sm btn-outline-danger"><?= esc(lang('Browse.lists.delete')) ?></summary>
                    <form class="d-flex flex-wrap align-items-center gap-2 mt-2" method="post" action="/lists/<?= $list['id'] ?>/delete">
                        <?= csrf_field() ?>
                        <span class="small"><?= esc(lang('Browse.lists.deleteHelp')) ?></span>
                        <button type="submit" class="btn btn-sm btn-danger"><?= esc(lang('Browse.lists.deleteConfirm')) ?></button>
                    </form>
                </details>
            </div>
        </section>
    </div>
<?php endif ?>
<?= $this->endSection() ?>
