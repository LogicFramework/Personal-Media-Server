<?php /** Variables: $current, "titles" or "files". */ ?>
<ul class="nav nav-pills mb-3">
    <?php foreach (['titles' => ['/admin/review', 'Catalog.correction.titles'], 'files' => ['/admin/files', 'Catalog.correction.files']] as $key => [$address, $label]): ?>
        <li class="nav-item">
            <a class="nav-link<?= $current === $key ? ' active' : '' ?>" href="<?= $address ?>"<?= $current === $key ? ' aria-current="page"' : '' ?>><?= esc(lang($label)) ?></a>
        </li>
    <?php endforeach ?>
</ul>
