<?php /** Poster card. Variables: $item. */ ?>
<a class="pms-card" href="/preview/titles/<?= esc($item->slug, 'attr') ?>">
    <span class="pms-art pms-art-<?= $item->art ?>">
        <?= icon('movie') ?>
        <?php if ($item->watched): ?>
            <span class="pms-badge"><?= icon('check') ?><span class="visually-hidden"><?= esc(lang('Preview.watched')) ?></span></span>
        <?php elseif ($item->recent): ?>
            <span class="pms-badge pms-badge-new"><?= esc(lang('Preview.new')) ?></span>
        <?php endif ?>
        <?php if ($item->percent > 0): ?>
            <progress class="pms-progress" max="100" value="<?= $item->percent ?>" aria-hidden="true"></progress>
        <?php endif ?>
    </span>
    <span class="pms-card-title" dir="auto"><?= esc($item->name) ?></span>
    <span class="pms-card-meta"><?= esc($item->percent > 0 ? lang('Preview.timeLeft', [$item->minutesLeft()]) : (string) $item->year) ?></span>
</a>
