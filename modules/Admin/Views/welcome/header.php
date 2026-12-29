<?php
/**
 * The top of every step of the assistant. Variables: $number (2 to 5), $heading, $intro.
 */
?>
<div class="d-flex flex-wrap gap-2 align-items-baseline mb-2">
    <p class="text-body-secondary mb-0 me-auto"><?= esc(lang('Admin.welcome.step', [$number, 5])) ?></p>
    <form method="post" action="/welcome/later">
        <?= csrf_field() ?>
        <button class="btn btn-link btn-sm p-0" type="submit"><?= esc(lang('Admin.welcome.later')) ?></button>
    </form>
</div>
<progress class="pms-welcome-progress mb-3" max="5" value="<?= esc((string) $number, 'attr') ?>" aria-label="<?= esc(lang('Admin.welcome.step', [$number, 5]), 'attr') ?>"></progress>
<h1 class="h3 mb-2"><?= esc($heading) ?></h1>
<p class="text-body-secondary"><?= esc($intro) ?></p>
