<?php
/** A show another module brings into the list. Variables: $item (name, url, note, poster). */
?>
<div>
    <a class="pms-card" href="<?= esc($item['url'], 'attr') ?>">
        <span class="pms-art pms-art-<?= abs(crc32((string) $item['name'])) % 8 + 1 ?>">
            <?php if (! empty($item['poster'])): ?>
                <img src="<?= esc($item['poster'], 'attr') ?>" alt="" loading="lazy" decoding="async">
            <?php else: ?>
                <?= icon('tv') ?>
            <?php endif ?>
        </span>
        <span class="pms-card-title" dir="auto"><?= esc($item['name']) ?></span>
        <span class="pms-card-meta"><?= esc($item['note'] ?? '') ?></span>
    </a>
</div>
