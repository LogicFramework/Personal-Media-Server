<?php /** Variables: $tab, "sources" or "ai". */ ?>
<ul class="nav nav-pills mb-3">
    <?php foreach (['sources' => ['/admin/sources', 'Sources.web.tabSources'], 'ai' => ['/admin/sources/ai', 'Sources.web.tabAi']] as $key => [$address, $label]): ?>
        <li class="nav-item">
            <a class="nav-link<?= $tab === $key ? ' active' : '' ?>" href="<?= $address ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= esc(lang($label)) ?></a>
        </li>
    <?php endforeach ?>
</ul>
