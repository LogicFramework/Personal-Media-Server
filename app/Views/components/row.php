<?php /** A short horizontal row, moved only by the viewer. Variables: $heading, $items, $id. */ ?>
<section aria-labelledby="<?= esc($id, 'attr') ?>">
    <h2 class="pms-section-title" id="<?= esc($id, 'attr') ?>"><?= esc($heading) ?></h2>
    <div class="pms-row">
        <?php foreach ($items as $item): ?>
            <?= view('components/card', ['item' => $item], ['saveData' => false]) ?>
        <?php endforeach ?>
    </div>
</section>
