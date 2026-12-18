<?php
/** Coming episodes by day. Variables: $all, $today (`YYYY-MM-DD`), $days (Calendar::days()). */

use CodeIgniter\I18n\Time;

$tomorrow = Time::parse($today, app_timezone())->addDays(1)->format('Y-m-d');
$dayName  = static fn (string $date): string => match ($date) {
    $today    => lang('Browse.calendar.today'),
    $tomorrow => lang('Browse.calendar.tomorrow'),
    default   => Time::parse($date, app_timezone())->toLocalizedString('EEEE, d MMMM'),
};
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h3 m-0"><?= esc(lang('Browse.calendar.title')) ?></h1>
    <nav class="d-flex gap-2" aria-label="<?= esc(lang('Browse.calendar.which'), 'attr') ?>">
        <a class="btn btn-sm <?= $all ? 'btn-quiet' : 'btn-primary' ?>" href="/calendar" <?= $all ? '' : 'aria-current="page"' ?>><?= esc(lang('Browse.calendar.mine')) ?></a>
        <a class="btn btn-sm <?= $all ? 'btn-primary' : 'btn-quiet' ?>" href="/calendar?all=1" <?= $all ? 'aria-current="page"' : '' ?>><?= esc(lang('Browse.calendar.all')) ?></a>
    </nav>
</div>
<p class="text-body-secondary small"><?= esc(lang('Browse.calendar.help', [\Modules\Browse\Services\Calendar::DAYS])) ?></p>

<?php if ($days === []): ?>
    <p class="pms-panel text-body-secondary"><?= esc(lang($all ? 'Browse.calendar.noneAll' : 'Browse.calendar.none')) ?></p>
<?php endif ?>

<?php foreach ($days as $day): ?>
    <section class="mb-4" aria-labelledby="day-<?= esc($day['date'], 'attr') ?>">
        <h2 class="pms-section-title h5" id="day-<?= esc($day['date'], 'attr') ?>">
            <time datetime="<?= esc($day['date'], 'attr') ?>"><?= esc($dayName($day['date'])) ?></time>
        </h2>
        <ul class="list-group">
            <?php foreach ($day['episodes'] as $entry): ?>
                <?php $episode = $entry['episode'] ?>
                <li class="list-group-item pms-calendar-entry">
                    <a class="pms-calendar-poster pms-art" href="/titles/<?= $entry['showId'] ?>" tabindex="-1" aria-hidden="true">
                        <?php if ($entry['poster'] !== null): ?>
                            <img src="<?= esc($entry['poster'], 'attr') ?>" alt="" loading="lazy" decoding="async">
                        <?php endif ?>
                    </a>
                    <div class="min-w-0">
                        <a class="fw-semibold text-break" href="/titles/<?= $entry['showId'] ?>" dir="auto"><?= esc($entry['name']) ?></a>
                        <p class="small text-body-secondary mb-0">
                            <span dir="ltr"><?= esc(lang('Browse.code', [$episode->season, $episode->episode])) ?></span>
                            <?php if ($episode->name !== ''): ?>
                                · <span dir="auto"><?= esc($episode->name) ?></span>
                            <?php endif ?>
                        </p>
                    </div>
                </li>
            <?php endforeach ?>
        </ul>
    </section>
<?php endforeach ?>
<?= $this->endSection() ?>
