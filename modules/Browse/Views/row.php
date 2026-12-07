<?php /** A short horizontal row. Variables: $heading, $cards, $id, $quick, $links (address => label). */ ?>
<section aria-labelledby="<?= esc($id, 'attr') ?>">
    <div class="d-flex flex-wrap align-items-baseline gap-3">
        <h2 class="pms-section-title me-auto" id="<?= esc($id, 'attr') ?>"><?= esc($heading) ?></h2>
        <?php foreach ($links as $href => $label): ?>
            <a class="small pms-link" href="<?= esc($href) ?>"><?= esc($label) ?></a>
        <?php endforeach ?>
    </div>
    <div class="pms-row">
        <?php foreach ($cards as $card): ?>
            <?= view('Modules\Browse\Views\card', ['card' => $card, 'quick' => $quick], ['saveData' => false]) ?>
        <?php endforeach ?>
    </div>
</section>
