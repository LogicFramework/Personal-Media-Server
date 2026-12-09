<?php
/** A show another module brings into the list. Variables: $item (name, url, note). */
?>
<div>
    <a class="pms-card" href="<?= esc($item['url'], 'attr') ?>">
        <span class="pms-art pms-art-<?= abs(crc32((string) $item['name'])) % 8 + 1 ?>"><?= icon('tv') ?></span>
        <span class="pms-card-title" dir="auto"><?= esc($item['name']) ?></span>
        <span class="pms-card-meta"><?= esc($item['note'] ?? '') ?></span>
    </a>
</div>
