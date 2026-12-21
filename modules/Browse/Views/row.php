<?php /** A short horizontal row. Variables: $heading, $cards, $id, $quick, $links (address => label). */ ?>
<section aria-labelledby="<?= esc($id, 'attr') ?>">
    <div class="pms-row-head">
        <h2 class="pms-section-title" id="<?= esc($id, 'attr') ?>"><?= esc($heading) ?></h2>
        <?php foreach ($links as $href => $label): ?>
            <a class="pms-row-link" href="<?= esc($href) ?>" aria-describedby="<?= esc($id, 'attr') ?>"><?= esc($label) ?><span class="pms-flip d-inline-flex"><?= icon('chevron') ?></span></a>
        <?php endforeach ?>
    </div>
    <div class="pms-row">
        <?php foreach ($cards as $card): ?>
            <?= view('Modules\Browse\Views\card', ['card' => $card, 'quick' => $quick], ['saveData' => false]) ?>
        <?php endforeach ?>
    </div>
</section>
