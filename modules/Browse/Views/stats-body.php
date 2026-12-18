<?php
/**
 * The figures of ViewingStatistics::of(), for a person or the whole server. Variables: $stats and
 * $base (the address of the page, for the year links). Every chart is a table: a screen reader
 * reads the numbers, the bars are drawn beside them.
 */

use CodeIgniter\I18n\Time;

$locale = service('language')->getLocale();
$number = static fn (float|int $value): string => (new NumberFormatter($locale, NumberFormatter::DECIMAL))->format($value);
// A bar as wide as the value is of the largest: an SVG rectangle, no inline style.
$bar = static function (float|int $value, float|int $most): string {
    $width = $most > 0 ? round(100 * $value / $most, 1) : 0;

    return '<svg class="pms-bar" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
        . '<rect width="' . $width . '" height="8" rx="1"/></svg>';
};
$table = static function (string $caption, array $rows, string $valueLabel, callable $label, string $key) use ($bar, $number): string {
    if ($rows === []) {
        return '';
    }

    $most = max(array_map(static fn ($r) => is_array($r) ? $r[$key] : $r, $rows));
    $html = '<table class="table table-sm pms-stats-table"><caption>' . esc($caption) . '</caption><thead><tr>'
        . '<th scope="col">' . esc(lang('Browse.stats.what')) . '</th><th scope="col" class="text-end">' . esc($valueLabel) . '</th>'
        . '<th scope="col" class="pms-stats-bar"><span class="visually-hidden">' . esc(lang('Browse.stats.chart')) . '</span></th></tr></thead><tbody>';

    foreach ($rows as $name => $row) {
        $value = is_array($row) ? $row[$key] : $row;
        $html .= '<tr><th scope="row" class="fw-normal text-break" dir="auto">' . $label($name, $row) . '</th>'
            . '<td class="text-end text-nowrap">' . esc($number($value)) . '</td><td class="pms-stats-bar">' . $bar($value, $most) . '</td></tr>';
    }

    return $html . '</tbody></table>';
};
$titled = static fn ($index, array $row): string => $row['url'] === null ? esc($row['name']) : '<a href="' . esc($row['url'], 'attr') . '">' . esc($row['name']) . '</a>';
?>
<nav class="d-flex flex-wrap gap-1 mb-3" aria-label="<?= esc(lang('Browse.stats.years'), 'attr') ?>">
    <?php foreach (array_reverse($stats['years']) as $year): ?>
        <a class="btn btn-sm btn-quiet<?= $year === $stats['year'] ? ' active' : '' ?>" <?= $year === $stats['year'] ? 'aria-current="page"' : '' ?>
           href="<?= esc($base . '?year=' . $year, 'attr') ?>"><?= $year ?></a>
    <?php endforeach ?>
</nav>

<section class="pms-panel mb-4" aria-labelledby="stats-year">
    <h2 class="h5" id="stats-year"><?= esc(lang('Browse.stats.yearTitle', [$stats['year']])) ?></h2>
    <?php if ($stats['totals']['viewings'] === 0): ?>
        <p class="mb-0 text-body-secondary"><?= esc(lang('Browse.stats.nothing')) ?></p>
    <?php else: ?>
        <dl class="pms-stats-figures mb-0">
            <?php foreach (['hours' => $stats['totals']['hours'], 'viewings' => $stats['totals']['viewings'], 'finished' => $stats['totals']['finished'], 'showsCount' => $stats['totals']['shows'], 'moviesCount' => $stats['totals']['movies']] as $key => $value): ?>
                <div><dt><?= esc(lang('Browse.stats.' . $key)) ?></dt><dd><?= esc($number($value)) ?></dd></div>
            <?php endforeach ?>
        </dl>
        <?php $top = $stats['shows'][0] ?? $stats['movies'][0] ?? null ?>
        <?php if ($top !== null): ?>
            <p class="mt-3 mb-0"><?= esc(lang('Browse.stats.mostWatched')) ?> <strong dir="auto"><?= $titled(0, $top) ?></strong></p>
        <?php endif ?>
    <?php endif ?>
</section>

<?= $table(
    lang('Browse.stats.months'),
    array_combine(array_map(static fn (array $m): string => $m['month']->format('Y-m'), $stats['months']), $stats['months']),
    lang('Browse.stats.hours'),
    static fn ($key, array $m): string => esc(Time::createFromInstance($m['month'], $locale)->toLocalizedString('LLL yyyy')),
    'hours',
) ?>

<div class="row g-4">
    <div class="col-lg-6"><?= $table(lang('Browse.stats.topShows'), $stats['shows'], lang('Browse.stats.viewings'), $titled, 'viewings') ?></div>
    <div class="col-lg-6"><?= $table(lang('Browse.stats.topMovies'), $stats['movies'], lang('Browse.stats.viewings'), $titled, 'viewings') ?></div>
    <div class="col-lg-6"><?= $table(lang('Browse.stats.genres'), $stats['genres'], lang('Browse.stats.viewings'), static fn ($name): string => esc((string) $name), 'viewings') ?></div>
    <div class="col-lg-6"><?= $table(
        lang('Browse.stats.languages'),
        $stats['languages'],
        lang('Browse.stats.viewings'),
        static fn ($code): string => esc(mb_convert_case(Locale::getDisplayLanguage((string) $code, $locale), MB_CASE_TITLE)),
        'viewings',
    ) ?></div>
    <?php if ($stats['totals']['viewings'] > 0): ?>
        <div class="col-lg-6"><?= $table(
            lang('Browse.stats.where'),
            array_filter($stats['targets']),
            lang('Browse.stats.viewings'),
            static fn ($target): string => esc(lang('Browse.stats.targets.' . $target)),
            'viewings',
        ) ?></div>
    <?php endif ?>
    <?php if (($people ?? false) && $stats['people'] !== []): ?>
        <div class="col-lg-6"><?= $table(lang('Browse.stats.people'), $stats['people'], lang('Browse.stats.hours'), static fn ($i, array $p): string => esc($p['name']), 'hours') ?></div>
    <?php endif ?>
</div>
<p class="small text-body-secondary mt-3"><?= esc(lang('Browse.stats.howCounted')) ?></p>
