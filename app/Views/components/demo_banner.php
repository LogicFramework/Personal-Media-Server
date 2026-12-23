<?php

use App\Support\Demo;

/** Shown on every page of the public demo, the sign-in page included. */
?>
<div class="alert alert-warning rounded-0 border-0 mb-0 py-2 small text-center" role="note" data-demo-banner>
    <strong><?= esc(lang('App.demo.banner')) ?></strong>
    <a class="alert-link ms-2" href="<?= esc(Demo::SOURCE_URL, 'attr') ?>" rel="noopener"><?= esc(lang('App.demo.source')) ?></a>
    <a class="alert-link ms-2" href="<?= esc(Demo::CREDITS_URL, 'attr') ?>" rel="noopener"><?= esc(lang('App.demo.credits')) ?></a>
</div>
