<?php /** The name of the title on a slide. Variables: $card, $tag (h1 or h2), $first. */ ?>
<<?= $tag ?><?= $first ? ' id="featured"' : '' ?> class="pms-hs-title" dir="auto"><?= esc($card->name) ?></<?= $tag ?>>
