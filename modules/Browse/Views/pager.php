<?php
/** Numbered pages. Variables: $page, $pages, $path, $query. */
if ($pages < 2) {
    return;
}

$numbers = array_unique(array_filter(
    [1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages],
    static fn (int $number): bool => $number >= 1 && $number <= $pages,
));
sort($numbers);
$address = static fn (int $number): string => $path . '?' . http_build_query($query + ($number === 1 ? [] : ['page' => $number]));
$last    = 0;
?>
<nav class="mt-4" aria-label="<?= esc(lang('Catalog.pages'), 'attr') ?>">
    <ul class="pagination flex-wrap justify-content-center gap-1">
        <?php if ($page > 1): ?>
            <li class="page-item"><a class="page-link" rel="prev" href="<?= esc($address($page - 1)) ?>"><?= esc(lang('Catalog.previous')) ?></a></li>
        <?php endif ?>
        <?php foreach ($numbers as $number): ?>
            <?php if ($number > $last + 1): ?>
                <li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li>
            <?php endif ?>
            <?php $last = $number ?>
            <li class="page-item<?= $number === $page ? ' active' : '' ?>">
                <a class="page-link" href="<?= esc($address($number)) ?>" aria-label="<?= esc(lang('Browse.list.pageNumber', [$number]), 'attr') ?>"
                   <?= $number === $page ? 'aria-current="page"' : '' ?>><?= $number ?></a>
            </li>
        <?php endforeach ?>
        <?php if ($page < $pages): ?>
            <li class="page-item"><a class="page-link" rel="next" href="<?= esc($address($page + 1)) ?>"><?= esc(lang('Catalog.next')) ?></a></li>
        <?php endif ?>
    </ul>
</nav>
